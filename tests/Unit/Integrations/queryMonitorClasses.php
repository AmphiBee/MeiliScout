<?php

declare(strict_types=1);

// The classes of Query Monitor the panel extends, declared when a test asks for
// them (never when the file loads). What they print for a test is a marker.

namespace Pollora\MeiliScout\Tests\SeoArea;

function declareQueryMonitor(): void
{
    if (class_exists('QM_Collector', false)) {
        return;
    }

    eval('#[AllowDynamicProperties] class QM_Data {}
        abstract class QM_Collector {
            public $id = "";
            protected $data;
            public function __construct() { $this->data = $this->get_storage(); }
            public function id() { return $this->id; }
            public function get_data() { return $this->data; }
            public function get_storage(): QM_Data { return new QM_Data; }
        }
        abstract class QM_DataCollector extends QM_Collector {}
        class QM_Collectors {
            public static function get($id) { return $GLOBALS["seo_area_collectors"][$id] ?? null; }
        }
        abstract class QM_Output_Html {
            public function __construct(protected $collector) {}
            protected function menu(array $args) { return $args; }
            protected function before_tabular_output() { echo "<table>"; }
            protected function after_tabular_output() { echo "</table>"; }
            protected function before_non_tabular_output() { echo "<div>"; }
            protected function after_non_tabular_output() { echo "</div>"; }
        }');
}
