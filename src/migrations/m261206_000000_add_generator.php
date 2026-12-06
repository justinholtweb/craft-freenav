<?php

namespace justinholt\freenav\migrations;

use craft\db\Migration;

/**
 * Adds `freenav_nodes.generator`: what a node lists as generated children (a section, category group
 * or product type), if anything.
 */
class m261206_000000_add_generator extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists('{{%freenav_nodes}}', 'generator')) {
            $this->addColumn('{{%freenav_nodes}}', 'generator', $this->text()->after('visibilityRules'));
        }

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->columnExists('{{%freenav_nodes}}', 'generator')) {
            $this->dropColumn('{{%freenav_nodes}}', 'generator');
        }

        return true;
    }
}
