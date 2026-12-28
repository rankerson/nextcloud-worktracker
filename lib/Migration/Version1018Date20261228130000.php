<?php
declare(strict_types=1);

namespace OCA\WorkTracker\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1018Date20261228130000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $table = $schema->getTable('worktracker_projects');
        if (!$table->hasColumn('is_global')) {
            $table->addColumn('is_global', 'smallint', ['notnull' => true, 'default' => 0]);
        }
        if (!$table->hasColumn('archived')) {
            $table->addColumn('archived', 'smallint', ['notnull' => true, 'default' => 0]);
        }
        return $schema;
    }
}
