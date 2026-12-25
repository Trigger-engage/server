<?php

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsWorkspaces;
use Tests\TestCase;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Services\ZeptoMailEvents;

/**
 * A delivery, open or click report must find its message through an index.
 * Without one, a large broadcast's reports each read the whole messages table
 * and between them hold every PHP worker on the host.
 */
class MessageLookupIndexTest extends TestCase
{
    use BuildsWorkspaces, RefreshDatabase;

    private const PROVIDER_ID = 'messages_provider_message_id_index';

    private const ADDRESS = 'messages_to_address_lower_index';

    public function test_a_zeptomail_report_can_find_its_message_through_an_index_either_way(): void
    {
        [$workspace] = $this->makeWorkspace();
        $channel = $this->makeLogEmailChannel($workspace);
        $person = Person::create(['workspace_id' => $workspace->id, 'external_id' => 'u1', 'email' => 'ada@example.com']);
        $message = Message::create([
            'workspace_id' => $workspace->id,
            'person_id' => $person->id,
            'channel' => 'email',
            'to_address' => 'Ada@Example.com',
            'subject' => 'Your session notes',
            'status' => 'sent',
            'sent_at' => now()->subMinute(),
        ]);

        $lookups = [];
        DB::listen(function ($query) use (&$lookups): void {
            if (Str::startsWith($query->sql, 'select * from "messages"')) {
                $lookups[] = [$query->sql, $query->bindings];
            }
        });

        $find = new \ReflectionMethod(ZeptoMailEvents::class, 'find');
        $found = $find->invoke(app(ZeptoMailEvents::class), $channel, [
            'request_id' => 'request-1',
            'email_info' => [
                'subject' => 'Your session notes',
                'to' => [['email_address' => ['address' => 'ada@example.com']]],
            ],
        ]);

        $this->assertTrue($message->is($found));
        $this->assertCount(2, $lookups, 'By the provider id first, then by the address.');

        // SQLite refuses INDEXED BY when the query cannot use that index.
        foreach ([self::PROVIDER_ID, self::ADDRESS] as $n => $index) {
            [$sql, $bindings] = $lookups[$n];
            DB::select(Str::replaceFirst('from "messages"', 'from "messages" indexed by "'.$index.'"', $sql), $bindings);
        }
    }

    public function test_a_host_that_added_the_indexes_by_hand_can_still_migrate(): void
    {
        $migration = $this->migration();
        $migration->down();
        $this->assertFalse(Schema::hasIndex('messages', self::PROVIDER_ID));
        $this->assertFalse(Schema::hasIndex('messages', self::ADDRESS));

        DB::statement('create index '.self::PROVIDER_ID.' on messages (provider_message_id)');
        $migration->up();
        $this->assertTrue(Schema::hasIndex('messages', self::PROVIDER_ID));
        $this->assertTrue(Schema::hasIndex('messages', self::ADDRESS), 'The one that was missing is added.');

        $migration->up();
        $this->assertCount(1, array_filter(
            Schema::getIndexes('messages'),
            fn (array $index): bool => $index['name'] === self::ADDRESS,
        ));
    }

    private function migration(): Migration
    {
        return require database_path('migrations/trigger-engage/2026_12_25_000026_index_message_lookups_from_webhooks.php');
    }
}
