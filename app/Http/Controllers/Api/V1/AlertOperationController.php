<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AlertOperationWriteRequest;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\AlertOperationResource;
use App\Http\Resources\Api\V1\JsonApiResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\AlertOperation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class AlertOperationController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(AlertOperationResource::class, AlertOperation::query());
    }

    public function show(ResourceRequest $request, AlertOperation $alertOperation): AlertOperationResource
    {
        return $request->single(AlertOperationResource::class, $alertOperation);
    }

    public function store(AlertOperationWriteRequest $request): JsonResponse
    {
        return $request->saved($this->save($request, new AlertOperation), created: true);
    }

    public function update(AlertOperationWriteRequest $request, AlertOperation $alertOperation): JsonApiResource
    {
        return $request->saved($this->save($request, $alertOperation));
    }

    public function destroy(ResourceRequest $request, AlertOperation $alertOperation): Response
    {
        return $request->destroy(
            $alertOperation,
            conflict: $alertOperation->alertRules()->exists() ? 'The operation is used by one or more alert rules.' : null,
        );
    }

    private function save(AlertOperationWriteRequest $request, AlertOperation $operation): AlertOperation
    {
        return DB::transaction(function () use ($request, $operation): AlertOperation {
            $operation->fill($request->columns())->save();

            $segments = $request->segments();
            if ($segments !== null) {
                $operation->replaceSegments($segments);
                $operation->unsetRelation('segments');
            }

            return $operation;
        });
    }
}
