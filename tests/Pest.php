<?php

declare(strict_types=1);

use JustinHoltWeb\FreeNav\Tests\TestCase;

/*
 |--------------------------------------------------------------------------
 | Suites
 |--------------------------------------------------------------------------
 |
 | Unit    — plain PHP, no Craft application. See tests/bootstrap.php.
 | Feature — a real Craft 6 install with FreeNav installed, on in-memory SQLite
 |           (CraftCms\Cms\Plugin\Testing\PluginTestCase), each test in a rolled-back
 |           transaction.
 |
 */

uses()->group('unit')->beforeEach(fn () => freenavUnitContainer())->in('Unit');
uses(TestCase::class)->group('feature')->in('Feature');
