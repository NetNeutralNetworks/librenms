<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\LibrenmsConfig;
use App\Models\AlertOperation;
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

final class AlertTransportGroupApiTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string URI = '/api/v1/alert-transport-groups';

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

    private function group(string $name = 'On call', AlertTransport ...$transports): AlertTransportGroup
    {
        $group = AlertTransportGroup::create(['transport_group_name' => $name]);
        $group->transports()->attach(array_column($transports, 'transport_id'));

        return $group;
    }

    /**
     * @return array{data: list<array{type: string, id: string}>}
     */
    private function linkage(AlertTransport ...$transports): array
    {
        return ['data' => array_values(array_map(fn (AlertTransport $transport): array => ['type' => 'alert-transports', 'id' => (string) $transport->transport_id], $transports))];
    }

    /**
     * The document shape clients rely on. Adding to it is fine, changing or removing anything
     * needs a new API version once v1 is out of beta, see doc/Developing/API-v1.md.
     */
    public function testDocumentShapeIsFrozen(): void
    {
        $group = $this->group();
        $id = $group->transport_group_id;
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->assertSame([
            'id' => (string) $id,
            'type' => 'alert-transport-groups',
            'attributes' => ['name' => 'On call'],
            'relationships' => ['transports' => ['links' => ['related' => route('api.v1.alert-transport-groups.transports', $id)]]],
            'links' => ['self' => route('api.v1.alert-transport-groups.show', $id)],
        ], $this->getJson(self::URI . "/$id")->assertOk()->json('data'));
    }

    public function testFilterAndSort(): void
    {
        $b = (string) $this->group('B group')->transport_group_id;
        $a = (string) $this->group('A group')->transport_group_id;
        Sanctum::actingAs(User::factory()->admin()->create());

        $ids = "filter[id][in]=$a,$b";
        $this->assertSame([$a], $this->listIds("$ids&filter[name]=A%20group"));
        $this->assertSame([$b], $this->listIds("$ids&filter[search]=b%20gr"));
        $this->assertSame([$a, $b], $this->listIds("$ids&sort=name"));
        $this->assertSame([$b, $a], $this->listIds("$ids&sort=-name"));
    }

    public function testTransportPermissionsApply(): void
    {
        $id = $this->group()->transport_group_id;

        // permissions can't be assigned after actingAs(), it changes the default guard
        $nobody = $this->userWithPermissions([]);
        $updater = $this->userWithPermissions(['alert-transport.update']);
        $viewer = $this->userWithPermissions(['alert-transport.view']);

        Sanctum::actingAs($nobody);
        $this->getJson(self::URI)->assertForbidden();
        $this->getJson(self::URI . "/$id")->assertForbidden();
        $this->getJson(self::URI . "/$id/transports")->assertForbidden();

        Sanctum::actingAs($updater);
        $this->assertSame([], $this->listIds("filter[id]=$id"));

        Sanctum::actingAs($viewer);
        $this->assertSame([(string) $id], $this->listIds("filter[id]=$id"));
        $this->getJson(self::URI . "/$id")->assertOk();
    }

    public function testTransportsRelationship(): void
    {
        $transport = AlertTransport::factory()->api(password: 'secret-password')->create();
        AlertTransport::factory()->create();
        $group = $this->group('On call', $transport);
        Sanctum::actingAs(User::factory()->admin()->create());

        $uri = self::URI . "/$group->transport_group_id/transports";
        $this->assertSame([(string) $transport->transport_id], $this->listIds('', $uri));
        $this->assertStringNotContainsString('secret-password', (string) $this->getJson($uri)->getContent());
    }

    public function testListQueriesDoNotGrowWithGroups(): void
    {
        $ids = implode(',', array_map(fn (int $i): int => $this->group("Group $i")->transport_group_id, range(1, 5)));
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

    public function testCreate(): void
    {
        $transport = AlertTransport::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['alert-transport.create']));

        $response = $this->send('POST', self::URI, [
            'type' => 'alert-transport-groups',
            'attributes' => ['name' => 'Night shift'],
            'relationships' => ['transports' => $this->linkage($transport)],
        ])->assertCreated()->assertJsonPath('data.attributes.name', 'Night shift');

        $group = AlertTransportGroup::where('transport_group_name', 'Night shift')->firstOrFail();
        $response->assertHeader('Location', route('api.v1.alert-transport-groups.show', $group->transport_group_id));
        $this->assertSame([$transport->transport_id], $group->transports->modelKeys());
    }

    public function testCreateValidation(): void
    {
        $transport = AlertTransport::factory()->create();
        $transports = ['transports' => $this->linkage($transport)];
        Sanctum::actingAs(User::factory()->admin()->create());
        $pointers = fn (array $members, int $status = 422): array => array_column(array_column(
            $this->send('POST', self::URI, ['type' => 'alert-transport-groups', ...$members])->assertStatus($status)->json('errors'), 'source'), 'pointer');

        $this->assertSame(['/data/attributes/name'], $pointers(['relationships' => $transports]));
        $this->assertSame(['/data/attributes/name'], $pointers(['attributes' => ['name' => str_repeat('n', 31)], 'relationships' => $transports]));
        $this->assertSame(['/data/attributes/name'], $pointers(['attributes' => ['name' => '<b>Bad</b>'], 'relationships' => $transports]));
        $this->assertSame(['/data/relationships/transports'], $pointers(['attributes' => ['name' => 'Bad']]));
        $this->assertSame(['/data/relationships/transports'], $pointers(['attributes' => ['name' => 'Bad'], 'relationships' => ['transports' => ['data' => []]]]));

        $transport->delete();
        $this->assertSame(['/data/relationships/transports/data'], $pointers(['attributes' => ['name' => 'Bad'], 'relationships' => $transports], 404));
        $this->assertFalse(AlertTransportGroup::where('transport_group_name', 'Bad')->exists());
    }

    public function testUpdateOnlyChangesWhatIsSent(): void
    {
        [$old, $new] = AlertTransport::factory()->count(2)->create()->all();
        $group = $this->group('Before', $old);
        Sanctum::actingAs($this->userWithPermissions(['alert-transport.update']));
        $uri = self::URI . "/$group->transport_group_id";
        $document = ['type' => 'alert-transport-groups', 'id' => (string) $group->transport_group_id];

        $this->send('PATCH', $uri, [...$document, 'attributes' => ['name' => 'After']])->assertOk()->assertJsonPath('data.attributes.name', 'After');
        $this->assertSame([$old->transport_id], $group->transports()->pluck('alert_transports.transport_id')->all());

        $this->send('PATCH', $uri, [...$document, 'relationships' => ['transports' => $this->linkage($new)]])->assertOk()->assertJsonPath('data.attributes.name', 'After');
        $this->assertSame([$new->transport_id], $group->transports()->pluck('alert_transports.transport_id')->all());

        $this->send('PATCH', $uri, [...$document, 'relationships' => ['transports' => ['data' => []]]])->assertStatus(422);
        $this->assertSame(1, $group->transports()->count());
    }

    public function testDeleteRemovesTheGroupFromOperations(): void
    {
        $transport = AlertTransport::factory()->create();
        $group = $this->group('On call', $transport);
        $operation = AlertOperation::create(['name' => 'Escalate']);
        $operation->replaceSegments([
            ['escalation_step_from' => 1, 'escalation_step_to' => null, 'start_in_seconds' => 0, 'step_duration_seconds' => 300, 'transports' => [$transport->transport_id], 'transport_groups' => [$group->transport_group_id]],
        ]);
        Sanctum::actingAs($this->userWithPermissions(['alert-transport.delete']));

        $this->delete(self::URI . "/$group->transport_group_id")->assertNoContent();

        $this->assertModelMissing($group);
        $this->assertModelExists($transport);
        $this->assertDatabaseMissing('transport_group_transport', ['transport_group_id' => $group->transport_group_id]);
        $segment = $operation->segments()->firstOrFail();
        $this->assertSame(0, $segment->transportGroups()->count());
        $this->assertSame(1, $segment->transportSingles()->count());
    }

    public function testWritesNeedTheirPermission(): void
    {
        $transport = AlertTransport::factory()->create();
        $group = $this->group('Kept', $transport);
        $uri = self::URI . "/$group->transport_group_id";
        $create = ['type' => 'alert-transport-groups', 'attributes' => ['name' => 'Denied'], 'relationships' => ['transports' => $this->linkage($transport)]];
        $update = ['type' => 'alert-transport-groups', 'id' => (string) $group->transport_group_id, 'attributes' => ['name' => 'Changed']];

        // permissions can't be assigned after actingAs(), it changes the default guard
        $updater = $this->userWithPermissions(['alert-transport.view', 'alert-transport.update']);
        $creator = $this->userWithPermissions(['alert-transport.view', 'alert-transport.create']);

        Sanctum::actingAs($updater);
        $this->send('POST', self::URI, $create)->assertForbidden();
        $this->delete($uri)->assertForbidden();

        Sanctum::actingAs($creator);
        $this->send('PATCH', $uri, $update)->assertForbidden();

        $this->assertSame('Kept', $group->refresh()->transport_group_name);
        $this->assertFalse(AlertTransportGroup::where('transport_group_name', 'Denied')->exists());
    }
}
