<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AlertTransportWriteRequest;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\AlertTransportResource;
use App\Http\Resources\Api\V1\JsonApiResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\AlertTransport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class AlertTransportController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(AlertTransportResource::class, AlertTransport::query());
    }

    public function show(ResourceRequest $request, AlertTransport $alertTransport): AlertTransportResource
    {
        return $request->single(AlertTransportResource::class, $alertTransport);
    }

    public function store(AlertTransportWriteRequest $request): JsonResponse
    {
        return $request->saved($this->save($request, new AlertTransport), created: true);
    }

    public function update(AlertTransportWriteRequest $request, AlertTransport $alertTransport): JsonApiResource
    {
        return $request->saved($this->save($request, $alertTransport));
    }

    public function destroy(ResourceRequest $request, AlertTransport $alertTransport): Response
    {
        return $request->destroy($alertTransport);
    }

    private function save(AlertTransportWriteRequest $request, AlertTransport $transport): AlertTransport
    {
        $request->fill($transport)->save();

        return $transport;
    }
}
