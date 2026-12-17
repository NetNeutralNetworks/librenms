<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\LibrenmsConfig;
use App\Models\AlertOperationTransportMap;
use App\Models\AlertOperationSegment;
use App\Models\AlertOperation;
use App\Models\AlertRule;
use App\Models\AlertTransport;
use App\Models\AlertTransportGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;

final class AlertOperationApiTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string URI = '/api/v1/alert-operations';

    protected function setUp(): void
    {
        parent::setUp();

        LibrenmsConfig::set('api.v1.enabled', true);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function userWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('api-test'));
        foreach (['api.access', ...$permissions] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission));
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function send(string $method, string $uri, array $data): TestResponse
    {
        return $this->json($method, $uri, ['data' => $data], ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * @return list<string>
     */
    private function listIds(string $query, string $uri = self::URI): array
    {
        return array_column($this->getJson($uri . '?' . $query)->assertOk()->json('data'), 'id');
    }

    /**
     * An operation with one segment for each list of transports.
     *
     * @param  array<model-property<AlertOperation>, mixed>  $attributes
     * @param  list<list<int>>  $segments
     */
    private function operation(array $attributes = [], array $segments = []): AlertOperation
    {
        $operation = AlertOperation::create(['name' => 'Operation ' . uniqid(), ...$attributes]);
        $operation->replaceSegments(array_map(fn (array $transports): array => [
            'escalation_step_from' => 1,
            'escalation_step_to' => null,
            'start_in_seconds' => 0,
            'step_duration_seconds' => 300,
            'transports' => $transports,
            'transport_groups' => [],
        ], $segments));

        return $operation;
    }

    public function testShowIsAJsonApiDocument(): void
    {
        $transport = AlertTransport::factory()->create();
        $group = AlertTransportGroup::create(['transport_group_name' => 'On call']);
        $operation = AlertOperation::create(['name' => 'Escalate', 'default_operation_step_duration_seconds' => 600, 'notifications_suppressed' => true]);
        $operation->replaceSegments([
            ['escalation_step_from' => 1, 'escalation_step_to' => 2, 'start_in_seconds' => 0, 'step_duration_seconds' => 300, 'transports' => [$transport->transport_id], 'transport_groups' => []],
            ['escalation_step_from' => 3, 'escalation_step_to' => null, 'start_in_seconds' => 60, 'step_duration_seconds' => 900, 'transports' => [], 'transport_groups' => [$group->transport_group_id]],
        ]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $operation->id)
            ->assertOk()
            ->assertJsonPath('data.id', (string) $operation->id)
            ->assertJsonPath('data.type', 'alert-operations')
            ->assertJsonPath('data.attributes.name', 'Escalate')
            ->assertJsonPath('data.attributes.defaultStepDuration', 600)
            ->assertJsonPath('data.attributes.isMuted', true)
            ->assertJsonPath('data.attributes.segments', [
                ['escalationStepFrom' => 1, 'escalationStepTo' => 2, 'startIn' => 0, 'stepDuration' => 300, 'transports' => [$transport->transport_id], 'transportGroups' => []],
                ['escalationStepFrom' => 3, 'escalationStepTo' => null, 'startIn' => 60, 'stepDuration' => 900, 'transports' => [], 'transportGroups' => [$group->transport_group_id]],
            ])
            ->assertJsonPath('data.links.self', route('api.v1.alert-operations.show', $operation->id))
            ->assertJsonPath('data.relationships.alertRules.links.related', route('api.v1.alert-operations.alertRules', $operation->id));
    }

    public function testFilterAndSort(): void
    {
        $b = $this->operation(['name' => 'B operation', 'notifications_suppressed' => true]);
        $a = $this->operation(['name' => 'A operation']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $ids = "filter[id][in]=$a->id,$b->id";
        $this->assertSame([(string) $a->id], $this->listIds("$ids&filter[name]=A%20operation"));
        $this->assertSame([(string) $b->id], $this->listIds("$ids&filter[isMuted]=true"));
        $this->assertSame([(string) $b->id], $this->listIds("$ids&filter[search]=b%20oper"));
        $this->assertSame([(string) $a->id, (string) $b->id], $this->listIds("$ids&sort=name"));
        $this->assertSame([(string) $b->id, (string) $a->id], $this->listIds("$ids&sort=-name"));
        $this->getJson(self::URI . '?sort=segments')->assertStatus(400);
        $this->getJson(self::URI . '?filter[segments]=x')->assertStatus(400);
    }

    public function testAlertRulePermissionsApply(): void
    {
        $operation = $this->operation();
        $none = $this->userWithPermissions([]);
        $viewer = $this->userWithPermissions(['alert-rule.view']);

        Sanctum::actingAs($none);
        $this->getJson(self::URI)->assertForbidden();
        $this->getJson(self::URI . '/' . $operation->id)->assertForbidden();

        Sanctum::actingAs($viewer);
        $this->assertSame([(string) $operation->id], $this->listIds("filter[id]=$operation->id"));
        $this->getJson(self::URI . '/' . $operation->id)->assertOk();
    }

    public function testAlertRulesRelationship(): void
    {
        $operation = $this->operation();
        $rule = AlertRule::factory()->create(['alert_operation_id' => $operation->id]);
        AlertRule::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->assertSame([(string) $rule->id], $this->listIds('', self::URI . "/$operation->id/alert-rules"));
    }

    public function testCreate(): void
    {
        $transport = AlertTransport::factory()->create();
        $group = AlertTransportGroup::create(['transport_group_name' => 'On call']);
        Sanctum::actingAs($this->userWithPermissions(['alert-rule.create']));
        $segments = [
            ['escalationStepFrom' => 1, 'escalationStepTo' => 1, 'startIn' => 0, 'stepDuration' => 300, 'transports' => [$transport->transport_id], 'transportGroups' => []],
            ['escalationStepFrom' => 2, 'escalationStepTo' => null, 'startIn' => 0, 'stepDuration' => 600, 'transports' => [], 'transportGroups' => [$group->transport_group_id]],
        ];

        $response = $this->send('POST', self::URI, [
            'type' => 'alert-operations',
            'attributes' => ['name' => 'Created operation', 'defaultStepDuration' => 120, 'segments' => [
                $segments[0],
                ['escalationStepFrom' => 2, 'startIn' => 0, 'stepDuration' => 600, 'transportGroups' => [$group->transport_group_id]],
            ]],
        ])->assertCreated();

        $operation = AlertOperation::where('name', 'Created operation')->firstOrFail();
        $response->assertHeader('Location', route('api.v1.alert-operations.show', $operation->id))
            ->assertJsonPath('data.id', (string) $operation->id)
            ->assertJsonPath('data.attributes.defaultStepDuration', 120)
            ->assertJsonPath('data.attributes.isMuted', false)
            ->assertJsonPath('data.attributes.segments', $segments);
        $this->assertSame([0, 1], $operation->segments()->pluck('position')->all());
    }

    public function testCreateValidation(): void
    {
        $transport = AlertTransport::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());
        $pointers = fn (array $attributes): array => array_column(array_column(
            $this->send('POST', self::URI, ['type' => 'alert-operations', 'attributes' => $attributes])->assertStatus(422)->json('errors'), 'source'), 'pointer');
        $segment = ['escalationStepFrom' => 1, 'startIn' => 0, 'stepDuration' => 300, 'transports' => [$transport->transport_id]];

        $this->assertEqualsCanonicalizing(['/data/attributes/name', '/data/attributes/segments'], $pointers([]));
        $this->assertSame(['/data/attributes/segments'], $pointers(['name' => 'Invalid', 'segments' => []]));
        $this->assertSame(['/data/attributes/segments/0/escalationStepTo'], $pointers(['name' => 'Invalid', 'segments' => [['escalationStepFrom' => 3, 'escalationStepTo' => 2] + $segment]]));
        $this->assertSame(['/data/attributes/segments/0/transports'], $pointers(['name' => 'Invalid', 'segments' => [['transports' => [99999999]] + $segment]]));
        $this->assertSame(['/data/attributes/segments/0'], $pointers(['name' => 'Invalid', 'segments' => [['position' => 4] + $segment]]));
        $this->assertEqualsCanonicalizing(
            ['/data/attributes/segments/1/transports', '/data/attributes/segments/1/transportGroups'],
            $pointers(['name' => 'Invalid', 'segments' => [$segment, ['escalationStepFrom' => 2, 'startIn' => 0, 'stepDuration' => 300]]]),
        );

        $this->assertFalse(AlertOperation::where('name', 'Invalid')->exists());
    }

    public function testUpdateOnlyChangesWhatIsSent(): void
    {
        [$old, $new] = AlertTransport::factory()->count(2)->create()->all();
        $operation = $this->operation(['name' => 'Before', 'default_operation_step_duration_seconds' => 60], [[$old->transport_id], [$old->transport_id]]);
        Sanctum::actingAs($this->userWithPermissions(['alert-rule.view', 'alert-rule.update']));
        $uri = self::URI . '/' . $operation->id;
        $id = (string) $operation->id;

        $this->send('PATCH', $uri, ['type' => 'alert-operations', 'id' => $id, 'attributes' => ['name' => 'After', 'isMuted' => true]])
            ->assertOk()
            ->assertJsonPath('data.attributes.name', 'After')
            ->assertJsonPath('data.attributes.defaultStepDuration', 60)
            ->assertJsonPath('data.attributes.isMuted', true)
            ->assertJsonCount(2, 'data.attributes.segments');

        $this->send('PATCH', $uri, ['type' => 'alert-operations', 'id' => $id, 'attributes' => ['segments' => [
            ['escalationStepFrom' => 1, 'startIn' => 30, 'stepDuration' => 90, 'transports' => [$new->transport_id]],
        ]]])->assertOk()
            ->assertJsonPath('data.attributes.name', 'After')
            ->assertJsonPath('data.attributes.segments', [
                ['escalationStepFrom' => 1, 'escalationStepTo' => null, 'startIn' => 30, 'stepDuration' => 90, 'transports' => [$new->transport_id], 'transportGroups' => []],
            ]);
        $this->assertSame(1, $operation->segments()->count());

        $this->send('PATCH', $uri, ['type' => 'alert-operations', 'id' => $id, 'attributes' => ['segments' => []]])->assertStatus(422);
        $this->assertSame(1, $operation->segments()->count());
    }

    public function testWritesNeedTheirPermission(): void
    {
        $transport = AlertTransport::factory()->create();
        $operation = $this->operation(['name' => 'Kept']);
        $create = ['type' => 'alert-operations', 'attributes' => ['name' => 'Denied', 'segments' => [['escalationStepFrom' => 1, 'startIn' => 0, 'stepDuration' => 300, 'transports' => [$transport->transport_id]]]]];
        $update = ['type' => 'alert-operations', 'id' => (string) $operation->id, 'attributes' => ['name' => 'Changed']];
        $updater = $this->userWithPermissions(['alert-rule.view', 'alert-rule.update']);
        $creator = $this->userWithPermissions(['alert-rule.view', 'alert-rule.create']);

        Sanctum::actingAs($updater);
        $this->send('POST', self::URI, $create)->assertForbidden();

        Sanctum::actingAs($creator);
        $this->send('PATCH', self::URI . '/' . $operation->id, $update)->assertForbidden();

        $this->assertSame('Kept', $operation->refresh()->name);
        $this->assertFalse(AlertOperation::where('name', 'Denied')->exists());
    }

    public function testReplaceIsNotAllowed(): void
    {
        $operation = $this->operation();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->putJson(self::URI . '/' . $operation->id, [])->assertStatus(405);

        $this->assertModelExists($operation);
    }

    public function testDelete(): void
    {
        $transport = AlertTransport::factory()->create();
        $operation = $this->operation(segments: [[$transport->transport_id], [$transport->transport_id]]);
        $segments = $operation->segments()->pluck('id');

        // permissions can't be assigned after actingAs(), it changes the default guard
        $updater = $this->userWithPermissions(['alert-rule.view', 'alert-rule.update']);
        $deleter = $this->userWithPermissions(['alert-rule.delete']);

        Sanctum::actingAs($updater);
        $this->delete(self::URI . '/' . $operation->id)->assertForbidden();
        $this->assertModelExists($operation);

        Sanctum::actingAs($deleter);
        $this->delete(self::URI . '/' . $operation->id)->assertNoContent();
        $this->assertModelMissing($operation);
        $this->assertModelExists($transport);
        $this->assertSame(0, AlertOperationSegment::whereKey($segments)->count());
        $this->assertSame(0, AlertOperationTransportMap::whereIn('segment_id', $segments)->count());
    }

    public function testAnOperationInUseCannotBeDeleted(): void
    {
        $operation = $this->operation(segments: [[AlertTransport::factory()->create()->transport_id]]);
        AlertRule::factory()->create(['alert_operation_id' => $operation->id]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->delete(self::URI . '/' . $operation->id)->assertStatus(409)
            ->assertJsonPath('errors.0.detail', 'The operation is used by one or more alert rules.');

        $this->assertModelExists($operation);
        $this->assertSame(1, $operation->segments()->count());
    }

    public function testListQueriesDoNotGrowWithOperations(): void
    {
        $transport = AlertTransport::factory()->create();
        $ids = collect(range(1, 5))->map(fn (): int => $this->operation([], [[$transport->transport_id], [$transport->transport_id]])->id)->implode(',');
        Sanctum::actingAs(User::factory()->admin()->create());

        $queries = function (int $pageSize) use ($ids): int {
            DB::flushQueryLog();
            $this->getJson(self::URI . "?filter[id][in]=$ids&page[size]=$pageSize")->assertOk();

            return count(DB::getQueryLog());
        };

        DB::enableQueryLog();
        $queries(1); // warm up user and permission caches
        $this->assertSame($queries(1), $queries(5));
    }

    /**
     * The document shape clients rely on. Adding to it is fine, changing or removing anything
     * needs a new API version once v1 is out of beta, see doc/Developing/API-v1.md.
     */
    public function testDocumentShapeIsFrozen(): void
    {
        $operation = $this->operation([], [[AlertTransport::factory()->create()->transport_id]]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $data = $this->getJson(self::URI . '/' . $operation->id)->assertOk()->json('data');

        $this->assertSame(['id', 'type', 'attributes', 'relationships', 'links'], array_keys($data));
        $this->assertSame(['name', 'defaultStepDuration', 'isMuted', 'segments'], array_keys($data['attributes']));
        $this->assertSame(['escalationStepFrom', 'escalationStepTo', 'startIn', 'stepDuration', 'transports', 'transportGroups'], array_keys($data['attributes']['segments'][0]));
        $this->assertSame(['alertRules'], array_keys($data['relationships']));
    }
}
