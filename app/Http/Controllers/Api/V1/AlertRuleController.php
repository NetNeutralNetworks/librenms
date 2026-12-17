<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Alerts\ClearAlertRuleAlerts;
use App\Actions\Alerts\SaveAlertRule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AlertRuleWriteRequest;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\AlertRuleResource;
use App\Http\Resources\Api\V1\JsonApiResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\AlertRule;
use App\Models\AlertTemplateMap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class AlertRuleController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(AlertRuleResource::class, AlertRule::query());
    }

    public function show(ResourceRequest $request, AlertRule $alertRule): AlertRuleResource
    {
        return $request->single(AlertRuleResource::class, $alertRule);
    }

    public function store(AlertRuleWriteRequest $request): JsonResponse
    {
        return $request->saved($this->save($request, new AlertRule), created: true);
    }

    public function update(AlertRuleWriteRequest $request, AlertRule $alertRule): JsonApiResource
    {
        return $request->saved($this->save($request, $alertRule));
    }

    public function destroy(ResourceRequest $request, AlertRule $alertRule): Response
    {
        return $request->destroy($alertRule);
    }

    private function save(AlertRuleWriteRequest $request, AlertRule $rule): AlertRule
    {
        return DB::transaction(function () use ($request, $rule): AlertRule {
            $wasEnabled = $rule->exists && ! $rule->disabled;
            $rule = (new SaveAlertRule)->execute($rule, $request->ruleAttributes(), $request->mappingIds());

            if ($request->hasRelationship('alertTemplate')) {
                AlertTemplateMap::where('alert_rule_id', $rule->id)->delete();
                $template = $request->toOne('alertTemplate');
                if ($template !== null) {
                    AlertTemplateMap::create(['alert_rule_id' => $rule->id, 'alert_templates_id' => $template]);
                }
            }

            if ($wasEnabled && $rule->disabled) {
                (new ClearAlertRuleAlerts)->execute($rule);
            }

            return $rule;
        });
    }
}
