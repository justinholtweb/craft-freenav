<?php

declare(strict_types=1);

namespace JustinHoltWeb\FreeNav\Tests;

use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\FreeNav\Tests\Support\CreatesContent;
use Override;

/**
 * A real Craft 6 install with FreeNav installed through its own install migration, on in-memory
 * SQLite, so the migrations, the node queries and the structure handling run against SQLite.
 */
abstract class TestCase extends PluginTestCase
{
    use CreatesContent;

    /**
     * SQLite only enforces foreign keys when asked, and ignores the pragma inside a transaction,
     * so it's set before each test's transaction. Nodes cascade with their elements.
     */
    #[Override]
    public function beginDatabaseTransaction(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        parent::beginDatabaseTransaction();
    }
}
