<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Middleware\EnforceJsonApi;
use App\Http\Resources\Api\V1\JsonApiResource;
use App\Http\Resources\Api\V1\Relationship;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Validator;

/**
 * A JSON:API document that creates (POST) or updates (PATCH) a v1 resource.
 *
 * Attributes and relationships use the names of the resource. An update only changes
 * the members it sends, a to-many relationship is replaced as a whole. Authorization uses
 * the model's policy: create, or update for the model in the route.
 *
 * Invalid members are a 422 that points to the member, a type or id that does not match
 * the endpoint is a 409 and a related resource that does not exist is a 404, as JSON:API requires.
 */
abstract class WriteRequest extends FormRequest
{
    /**
     * Related ids by relationship name, null for an empty to-one relationship.
     *
     * @var array<string, int|list<int>|null>
     */
    private array $related = [];

    /**
     * @return class-string<JsonApiResource>
     */
    abstract protected function resourceClass(): string;

    /**
     * Validation rules by attribute name, nested members use dots: segments.*.stepDuration.
     * Only these attributes may be sent.
     *
     * @return array<string, mixed>
     */
    abstract protected function attributeRules(): array;

    /**
     * Names of the relationships that may be sent, from the resource's relationships().
     *
     * @return list<string>
     */
    protected function writableRelationships(): array
    {
        return [];
    }

    public function creating(): bool
    {
        return $this->isMethod('POST');
    }

    /**
     * The model being updated, null when creating.
     */
    public function target(): ?Model
    {
        $class = $this->resourceClass()::$model;

        foreach ($this->route()?->parameters() ?? [] as $parameter) {
            if ($parameter instanceof $class) {
                return $parameter;
            }
        }

        return null;
    }

    public function authorize(): bool
    {
        $model = $this->target();

        return $model instanceof Model
            ? $this->user()->can('update', $model)
            : $this->user()->can('create', $this->resourceClass()::$model);
    }

    /**
     * Required when creating, an update may leave it out but not empty it.
     *
     * @return list<string>
     */
    protected function required(): array
    {
        return $this->creating() ? ['required'] : ['sometimes', 'required'];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $attributes = $this->attributeRules();
        $names = array_unique(array_map(fn (string $name): string => explode('.', $name)[0], array_keys($attributes)));
        $relationships = $this->writableRelationships();

        $rules = [
            'data' => ['required', 'array:type,id,attributes,relationships'],
            'data.type' => ['required', 'string'],
            'data.id' => $this->creating() ? ['prohibited'] : ['required', 'string'],
            'data.attributes' => ['sometimes', 'array:' . implode(',', $names)],
            'data.relationships' => $relationships === [] ? ['prohibited'] : ['sometimes', 'array:' . implode(',', $relationships)],
        ];

        foreach ($attributes as $name => $attributeRules) {
            $rules["data.attributes.$name"] = $attributeRules;
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'data.id.prohibited' => 'Client-generated ids are not supported.',
            'data.attributes.array' => 'Unsupported attribute, supported attributes are: :values.',
            'data.relationships.array' => 'Unsupported relationship, supported relationships are: :values.',
            'data.relationships.prohibited' => 'This resource has no relationships that can be set.',
        ];
    }

    /**
     * Use the member names in messages, not their path.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $names = [];
        foreach (array_keys($this->attributeRules()) as $name) {
            if (! str_contains($name, '*')) {
                $names["data.attributes.$name"] = $name;
            }
        }

        return $names;
    }

    /**
     * Subclasses add their own checks with validateResource(), which only runs for a valid document.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->assertMatchesEndpoint();
            $this->validateRelationships($validator);

            if ($validator->errors()->isEmpty()) {
                $this->validateResource($validator);
            }
        });
    }

    protected function validateResource(Validator $validator): void
    {
    }

    /**
     * The validated attributes by name, only the ones that were sent.
     *
     * @return array<string, mixed>
     */
    public function attributeValues(): array
    {
        return (array) $this->validated('data.attributes', []);
    }

    /**
     * Whether the relationship was sent, an update leaves the others as they are.
     */
    public function hasRelationship(string $name): bool
    {
        return array_key_exists($name, $this->related);
    }

    public function toOne(string $name): ?int
    {
        $id = $this->related[$name] ?? null;

        return is_int($id) ? $id : null;
    }

    /**
     * @return list<int>
     */
    public function toMany(string $name): array
    {
        $ids = $this->related[$name] ?? [];

        return is_array($ids) ? $ids : [];
    }

    /**
     * The saved resource, as 201 Created with its location, or 200 for an update.
     *
     * @return ($created is true ? JsonResponse : JsonApiResource)
     */
    public function saved(Model $model, bool $created = false): JsonApiResource|JsonResponse
    {
        $class = $this->resourceClass();
        $resource = new $class($model);

        if (! $created) {
            return $resource;
        }

        return $resource->response($this)->setStatusCode(201)->header('Location', $resource->toLinks($this)['self']);
    }

    protected function resourceType(): string
    {
        $class = $this->resourceClass();

        return new $class(new $class::$model)->toType($this);
    }

    private function assertMatchesEndpoint(): void
    {
        if ($this->input('data.type') !== $this->resourceType()) {
            abort(409, 'The resource type does not match the endpoint, expected ' . $this->resourceType() . '.');
        }

        $model = $this->target();
        if ($model instanceof Model && $this->input('data.id') !== (string) $model->getKey()) {
            abort(409, 'The resource id does not match the endpoint.');
        }
    }

    private function validateRelationships(Validator $validator): void
    {
        foreach ($this->writableRelationships() as $name) {
            $pointer = "data.relationships.$name";
            if (! $this->has($pointer)) {
                continue;
            }

            $relationship = $this->resourceClass()::relationship($name);
            $linkage = $this->input($pointer);
            if (! is_array($linkage) || array_keys($linkage) !== ['data']) {
                $validator->errors()->add($pointer, "The $name relationship must only have a data member.");

                continue;
            }

            $data = $linkage['data'];
            if ($relationship->toMany ? ! is_array($data) || ! array_is_list($data) : $data !== null && ! is_array($data)) {
                $validator->errors()->add("$pointer.data", $relationship->toMany
                    ? "The $name relationship must be a list of resource identifiers."
                    : "The $name relationship must be a resource identifier or null.");

                continue;
            }

            $ids = [];
            foreach ($relationship->toMany ? $data : array_filter([$data]) as $index => $identifier) {
                $id = $this->identifierId($relationship, $identifier);
                if ($id === null) {
                    $validator->errors()->add($relationship->toMany ? "$pointer.data.$index" : "$pointer.data", 'A resource identifier needs the type ' . $this->relatedType($relationship) . ' and an id.');

                    continue 2;
                }
                $ids[] = $id;
            }

            $ids = array_values(array_unique($ids));
            $this->assertRelatedExist($relationship, $ids);
            $this->related[$name] = $relationship->toMany ? $ids : ($ids[0] ?? null);
        }
    }

    private function identifierId(Relationship $relationship, mixed $identifier): ?int
    {
        if (! is_array($identifier) || ($identifier['type'] ?? null) !== $this->relatedType($relationship)) {
            return null;
        }

        $id = $identifier['id'] ?? null;

        return is_string($id) && ctype_digit($id) ? (int) $id : null;
    }

    private function relatedType(Relationship $relationship): string
    {
        $class = $relationship->resource;

        return new $class(new $class::$model)->toType($this);
    }

    /**
     * @param  list<int>  $ids
     */
    private function assertRelatedExist(Relationship $relationship, array $ids): void
    {
        $model = $relationship->resource::$model;
        if ($ids === [] || $model::query()->whereKey($ids)->count() === count($ids)) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'jsonapi' => ['version' => EnforceJsonApi::VERSION],
            'errors' => [[
                'status' => '404',
                'title' => 'Not Found',
                'detail' => "A related resource of the $relationship->name relationship does not exist.",
                'source' => ['pointer' => "/data/relationships/$relationship->name/data"],
            ]],
        ], 404));
    }
}
