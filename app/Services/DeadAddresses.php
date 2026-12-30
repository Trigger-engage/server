<?php

namespace TriggerEngage\Server\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use TriggerEngage\Server\Events\SubscriptionChanged;
use TriggerEngage\Server\Models\Person;

/**
 * Takes people off email when their address doesn't work, and puts them back
 * when they get a new one.
 *
 * Two things say an address is dead: the receiving side bounced an email for
 * good (`bounce`), or the provider would not even take it because the address
 * isn't one (`invalid`). Both only stop email. SMS and push carry on.
 */
class DeadAddresses
{
    public const REASONS = ['bounce', 'invalid'];

    /**
     * Why an email was turned away when the address itself is fine: our
     * reputation, what we wrote, or a server set up wrongly. These are the
     * provider's own words for them. One bad day with Gmail comes back as
     * thousands of these, and must not empty the list.
     */
    protected const NOT_THE_ADDRESS = '/\b(spam\w*|policy|content|virus|relay(ing)?|protocol|configuration|connection|blocked|block ?list\w*|blacklist\w*|reputation|invalid[\-_ ]sender)\b|\b5\.7\.\d+\b/i';

    /** SMTP for: no such mailbox or domain, badly written address, domain that takes no mail. */
    protected const NO_SUCH_ADDRESS = '/\b5\.1\.(?:1|2|3|10)\b/';

    private ?bool $remembersAddresses = null;

    /**
     * Stop email to everybody in the workspace who has this address. $at is
     * when it was found to be dead.
     *
     * @param  'bounce'|'invalid'  $reason
     * @return int how many people came off the list
     */
    public function remove(int $workspaceId, string $address, string $reason, CarbonInterface $at): int
    {
        $removed = 0;

        foreach ($this->reachableAt($workspaceId, $address, $at) as $person) {
            // Whoever already gets no email keeps the reason they have. If a
            // bounce replaced "unsubscribed", a new address would bring back
            // someone who asked us to stop.
            $row = $person->suppressions()->firstOrCreate(
                ['workspace_id' => $workspaceId, 'channel' => 'email'],
                ['reason' => $reason, ...($this->remembersAddresses() ? ['address' => self::clean($address)] : [])],
            );

            if ($row->wasRecentlyCreated) {
                $removed++;
                SubscriptionChanged::dispatch($person, 'channel', 'email', false, $reason);
            }
        }

        return $removed;
    }

    /**
     * The people `remove()` would take off email. Nobody whose address was
     * switched back on by hand after $at, and nobody it has worked for since.
     *
     * @return Collection<int, Person>
     */
    public function reachableAt(int $workspaceId, string $address, CarbonInterface $at): Collection
    {
        $address = self::clean($address);

        if ($address === '') {
            return new Collection;
        }

        return $this->withAddress($workspaceId, $address)
            ->whereDoesntHave('suppressions', fn (Builder $rows) => $rows->where('channel', 'email'))
            ->whereDoesntHave('messages', fn (Builder $messages) => $messages
                ->where('channel', 'email')
                ->whereRaw('lower(to_address) = ?', [$address])
                ->where(fn (Builder $query) => $query->where('delivered_at', '>', $at)->orWhere('opened_at', '>', $at)->orWhere('clicked_at', '>', $at)))
            ->get()
            // MySQL also takes josé@ for jose@, and those are two people.
            ->filter(fn (Person $person) => self::clean($person->email) === $address)
            // Missing on a host that hasn't migrated yet.
            ->reject(fn (Person $person) => ($person->getAttributes()['email_ok_at'] ?? null) && $person->email_ok_at->gte($at));
    }

    /** Someone has a new address, so what was wrong with the old one is over. */
    public function addressChanged(Person $person): void
    {
        $address = self::clean($person->email);

        if ($address === '' || $address === self::clean($person->getOriginal('email'))) {
            return;
        }

        $lifted = $person->suppressions()->where('channel', 'email')->whereIn('reason', self::REASONS)->get()
            ->reject(fn ($row) => self::clean($row->address ?? null) === $address)
            ->each->delete();

        if ($lifted->isNotEmpty() && ! $person->isSuppressed('email')) {
            SubscriptionChanged::dispatch($person, 'channel', 'email', true, 'new_address');
        }
    }

    /** Whether a bounce says the address is dead, going by the reason given. */
    public static function isTheAddress(string $reason): bool
    {
        return preg_match(self::NO_SUCH_ADDRESS, $reason) === 1 || preg_match(self::NOT_THE_ADDRESS, $reason) !== 1;
    }

    /**
     * Whether an email failed because the address isn't a real one. Only
     * answers that can mean nothing else count: a provider that is down or an
     * account over its limit says nothing about the address.
     */
    public static function refused(\Throwable|string|null $error, ?string $address): bool
    {
        $said = $error instanceof \Throwable ? $error->getMessage() : (string) $error;

        // Symfony refused to write to it. It says the same about a wrong
        // "from" address, so it has to be talking about this one.
        if ($error instanceof RfcComplianceException || str_contains($said, 'does not comply with addr-spec')) {
            return filled($address) && str_contains($said, trim((string) $address));
        }

        // ZeptoMail's code for "No valid recipients found".
        return str_contains($said, '"SMI_116"') || preg_match(self::NO_SUCH_ADDRESS, $said) === 1;
    }

    /** @return Builder<Person> */
    protected function withAddress(int $workspaceId, string $address): Builder
    {
        $people = Person::query()->where('workspace_id', $workspaceId);

        // MySQL compares without case and has an index on the plain column.
        // lower() would read every person for each bounce.
        return in_array($people->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
            ? $people->where('email', $address)
            : $people->whereRaw('lower(email) = ?', [$address]);
    }

    /** False on a host that has the code but not the migration yet. */
    protected function remembersAddresses(): bool
    {
        return $this->remembersAddresses ??= Schema::hasColumn('suppressions', 'address');
    }

    protected static function clean(?string $address): string
    {
        return mb_strtolower(trim((string) $address));
    }
}
