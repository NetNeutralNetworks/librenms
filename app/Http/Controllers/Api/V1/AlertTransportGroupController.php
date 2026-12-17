<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AlertTransportGroupWriteRequest;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\AlertTransportGroupResource;
use App\Http\Resources\Api\V1\JsonApiResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\AlertTransportGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class AlertTransportGroupController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(AlertTransportGroupResource::class, AlertTransportGroup::query());
    }

    public function show(ResourceRequest $request, AlertTransportGroup $alertTransportGroup): AlertTransportGroupResource
    {
        return $request->single(AlertTransportGroupResource::class, $alertTransportGroup);
    }

    public function store(AlertTransportGroupWriteRequest $request): JsonResponse
    {
        return $request->saved($this->save($request, new AlertTransportGroup), created: true);
    }

    public function update(AlertTransportGroupWriteRequest $request, AlertTransportGroup $alertTransportGroup): JsonApiResource
    {
        return $request->saved($this->save($request, $alertTransportGroup));
    }

    public function destroy(ResourceRequest $request, AlertTransportGroup $alertTransportGroup): Response
    {
        return $request->destroy($alertTransportGroup);
    }

    private function save(AlertTransportGroupWriteRequest $request, AlertTransportGroup $group): AlertTransportGroup
    {
        return DB::transaction(function () use ($request, $group): AlertTransportGroup {
            $group->fill($request->columns())->save();

            if ($request->hasRelationship('transports')) {
                $group->transports()->sync($request->toMany('transports'));
            }

            return $group;
        });
    }
}
