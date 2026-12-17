<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AlertTemplateWriteRequest;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\AlertTemplateResource;
use App\Http\Resources\Api\V1\JsonApiResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\AlertTemplate;
use App\Models\AlertTemplateMap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class AlertTemplateController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(AlertTemplateResource::class, AlertTemplate::query());
    }

    public function show(ResourceRequest $request, AlertTemplate $alertTemplate): AlertTemplateResource
    {
        return $request->single(AlertTemplateResource::class, $alertTemplate);
    }

    public function store(AlertTemplateWriteRequest $request): JsonResponse
    {
        return $request->saved($this->save($request, new AlertTemplate), created: true);
    }

    public function update(AlertTemplateWriteRequest $request, AlertTemplate $alertTemplate): JsonApiResource
    {
        return $request->saved($this->save($request, $alertTemplate));
    }

    public function destroy(ResourceRequest $request, AlertTemplate $alertTemplate): Response
    {
        return $request->destroy(
            $alertTemplate,
            conflict: $alertTemplate->name === AlertTemplateWriteRequest::DEFAULT_TEMPLATE ? 'The default template cannot be deleted.' : null,
        );
    }

    private function save(AlertTemplateWriteRequest $request, AlertTemplate $template): AlertTemplate
    {
        return DB::transaction(function () use ($request, $template): AlertTemplate {
            $template->fill($request->columns())->save();

            if ($request->hasRelationship('alertRules')) {
                $rules = $request->toMany('alertRules');
                // a rule only uses one template
                AlertTemplateMap::whereIn('alert_rule_id', $rules)->delete();
                $template->alertRules()->sync($rules);
            }

            return $template;
        });
    }
}
