<?php

namespace App\Actions\Alerts;

use App\Models\Device;
use Illuminate\Support\Facades\Blade;
use LibreNMS\Alert\AlertData;
use Throwable;

final class CheckAlertTemplateSyntax
{
    /**
     * Render each template with test data, so syntax errors are found when saving.
     *
     * @param  array<string, ?string>  $templates  Blade templates by field name
     * @return array<string, string> error message by field name
     */
    public function execute(array $templates): array
    {
        $device = new Device(['hostname' => 'test']);
        $device->device_id = 0;
        $data = [
            'id' => 0,
            'rule' => 'test',
            'name' => 'Test Rule',
            'severity' => 'critical',
            'extra' => '',
            'disabled' => 0,
            'query' => '',
            'builder' => [],
            'proc' => '',
            'invert_map' => 0,
            'notes' => '',
            'alert' => new AlertData(AlertData::testData($device)),
        ];

        $errors = [];
        foreach ($templates as $field => $template) {
            try {
                Blade::render($template ?? '', $data);
            } catch (Throwable $e) {
                $errors[$field] = __('Template failed to be parsed, please check the syntax.') . ' ' . $e->getMessage();
            }
        }

        return $errors;
    }
}
