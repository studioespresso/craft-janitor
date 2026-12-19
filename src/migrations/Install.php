<?php

namespace studioespresso\janitor\migrations;

use craft\db\Migration;
use craft\db\Table;
use studioespresso\janitor\services\Scan;

class Install extends Migration
{
    public function safeUp(): bool
    {
        $this->createTable(Scan::TABLE, [
            'assetId' => $this->integer()->notNull(),
            'volumeId' => $this->integer()->notNull(),
            'size' => $this->bigInteger()->unsigned(),
            'scannedAt' => $this->dateTime()->notNull(),
            'PRIMARY KEY([[assetId]])',
        ]);
        $this->createIndex(null, Scan::TABLE, ['size']);
        $this->createIndex(null, Scan::TABLE, ['volumeId']);
        $this->addForeignKey(null, Scan::TABLE, ['assetId'], Table::ASSETS, ['id'], 'CASCADE');

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Scan::TABLE);

        return true;
    }
}
