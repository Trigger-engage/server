<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every delivery, open and click report looks its message up by the
 * provider's id, and the first report about an email by its address. With
 * neither indexed, each lookup read the whole table. The reports from a large
 * broadcast arrive together, so those lookups piled up until they held every
 * PHP worker on the host.
 *
 * Each index is added only where it is missing: a host that hit this first may
 * have added them by hand, under these names.
 */
return new class extends Migration
{
    public const PROVIDER_ID = 'messages_provider_message_id_index';

    public const ADDRESS = 'messages_to_address_lower_index';

    public function up(): void
    {
        if (! Schema::hasIndex('messages', self::PROVIDER_ID)) {
            Schema::table('messages', function (Blueprint $table) {
                $table->index('provider_message_id', self::PROVIDER_ID);
            });
        }

        // On lower(to_address), because that is what the lookup compares: the
        // provider may change the case of the address it reports.
        if ($this->indexesExpressions(Schema::getConnection()) && ! Schema::hasIndex('messages', self::ADDRESS)) {
            Schema::table('messages', function (Blueprint $table) {
                $table->rawIndex('(lower(to_address))', self::ADDRESS);
            });
        }
    }

    public function down(): void
    {
        foreach ([self::ADDRESS, self::PROVIDER_ID] as $index) {
            if (Schema::hasIndex('messages', $index)) {
                Schema::table('messages', fn (Blueprint $table) => $table->dropIndex($index));
            }
        }
    }

    /** MariaDB has no expression indexes, and MySQL has them from 8.0.13. */
    private function indexesExpressions(Connection $connection): bool
    {
        return match ($connection->getDriverName()) {
            'mysql' => ! $connection->isMaria() && version_compare($connection->getServerVersion(), '8.0.13', '>='),
            'pgsql', 'sqlite' => true,
            default => false,
        };
    }
};
