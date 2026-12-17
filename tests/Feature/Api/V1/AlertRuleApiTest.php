<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\LibrenmsConfig;
use App\Models\Alert;
use App\Models\AlertOperation;
use App\Models\AlertRule;
use App\Models\AlertTemplate;
use App\Models\AlertTemplateMap;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Enum\AlertState;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;

final class AlertRuleApiTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string URI = '/api/v1/alert-rules';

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

    public function testShowIsAJsonApiDocument(): void
    {
        $builder = ['condition' => 'AND', 'rules' => [['id' => 'devices.status', 'operator' => 'equal', 'value' => '0']]];
        $rule = AlertRule::factory()->create([
            'name' => 'Device down',
            'severity' => 'critical',
            'disabled' => 0,
            'notes' => 'Check power',
            'proc' => 'https://example.com/procedure',
            'builder' => $builder,
            'query' => 'SELECT * FROM devices WHERE devices.status = 0',
            'extra' => ['mute' => true, 'invert' => true, 'recovery' => false, 'acknowledgement' => false, 'options' => ['override_query' => true]],
            'invert_map' => 1,
            'notify_per_entity' => 1,
            'max_entities' => 5,
        ]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $rule->id)
            ->assertOk()
            ->assertJsonPath('data.id', (string) $rule->id)
            ->assertJsonPath('data.type', 'alert-rules')
            ->assertJsonPath('data.attributes.name', 'Device down')
            ->assertJsonPath('data.attributes.severity', 'critical')
            ->assertJsonPath('data.attributes.isEnabled', true)
            ->assertJsonPath('data.attributes.notes', 'Check power')
            ->assertJsonPath('data.attributes.procedureUrl', 'https://example.com/procedure')
            ->assertJsonPath('data.attributes.builder', $builder)
            ->assertJsonPath('data.attributes.query', 'SELECT * FROM devices WHERE devices.status = 0')
            ->assertJsonPath('data.attributes.isQueryOverridden', true)
            ->assertJsonPath('data.attributes.isInverted', true)
            ->assertJsonPath('data.attributes.isMuted', true)
            ->assertJsonPath('data.attributes.isRecoveryNotificationEnabled', false)
            ->assertJsonPath('data.attributes.isAcknowledgementNotificationEnabled', false)
            ->assertJsonPath('data.attributes.isMappingInverted', true)
            ->assertJsonPath('data.attributes.isNotifiedPerEntity', true)
            ->assertJsonPath('data.attributes.maximumEntities', 5)
            ->assertJsonMissingPath('data.attributes.extra')
            ->assertJsonMissingPath('data.attributes.disabled')
            ->assertJsonPath('data.links.self', route('api.v1.alert-rules.show', $rule->id))
            ->assertJsonPath('data.relationships.devices.links.related', route('api.v1.alert-rules.devices', $rule->id))
            ->assertJsonPath('data.relationships.groups.links.related', route('api.v1.alert-rules.groups', $rule->id))
            ->assertJsonPath('data.relationships.locations.links.related', route('api.v1.alert-rules.locations', $rule->id))
            ->assertJsonPath('data.relationships.alertTemplate.links.related', route('api.v1.alert-rules.alertTemplate', $rule->id))
            ->assertJsonPath('data.relationships.alertOperation.links.related', route('api.v1.alert-rules.alertOperation', $rule->id))
            ->assertJsonMissingPath('data.relationships.devices.data');
    }

    public function testOptionDefaults(): void
    {
        $rule = AlertRule::factory()->create(['disabled' => 1]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $rule->id)
            ->assertOk()
            ->assertJsonPath('data.attributes.isEnabled', false)
            ->assertJsonPath('data.attributes.isQueryOverridden', false)
            ->assertJsonPath('data.attributes.isInverted', false)
            ->assertJsonPath('data.attributes.isMuted', false)
            ->assertJsonPath('data.attributes.isRecoveryNotificationEnabled', true)
            ->assertJsonPath('data.attributes.isAcknowledgementNotificationEnabled', true)
            ->assertJsonPath('data.attributes.isMappingInverted', false)
            ->assertJsonPath('data.attributes.isNotifiedPerEntity', false)
            ->assertJsonPath('data.attributes.maximumEntities', null);
    }

    public function testFilterAndSort(): void
    {
        $b = AlertRule::factory()->create(['name' => 'B rule', 'severity' => 'warning', 'disabled' => 1, 'notes' => 'needle', 'invert_map' => 1]);
        $a = AlertRule::factory()->create(['name' => 'A rule', 'severity' => 'critical', 'disabled' => 0]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $ids = "filter[id][in]=$a->id,$b->id";
        $this->assertSame([(string) $a->id], $this->listIds("$ids&filter[name]=A%20rule"));
        $this->assertSame([(string) $b->id], $this->listIds("$ids&filter[severity]=warning"));
        $this->assertSame([(string) $a->id], $this->listIds("$ids&filter[isEnabled]=true"));
        $this->assertSame([(string) $b->id], $this->listIds("$ids&filter[isEnabled]=false"));
        $this->assertSame([(string) $b->id], $this->listIds("$ids&filter[isMappingInverted]=true"));
        $this->assertSame([(string) $b->id], $this->listIds("$ids&filter[search]=needle"));
        $this->assertSame([(string) $a->id], $this->listIds("$ids&filter[search]=a%20rule"));
        $this->assertSame([(string) $a->id, (string) $b->id], $this->listIds("$ids&sort=name"));
        $this->assertSame([(string) $b->id, (string) $a->id], $this->listIds("$ids&sort=-name"));
        $this->assertSame([(string) $a->id, (string) $b->id], $this->listIds("$ids&sort=-severity"));
        $this->getJson(self::URI . '?sort=notes')->assertStatus(400);
        $this->getJson(self::URI . '?filter[query]=x')->assertStatus(400);
        $this->getJson(self::URI . '?include=devices')->assertStatus(400);
        $this->assertCount(2, $this->listIds("$ids&include=alertTemplate,alertOperation"));
    }

    public function testViewAnyPermissionIsRequired(): void
    {
        $rule = AlertRule::factory()->create();
        Sanctum::actingAs($this->userWithPermissions([]));

        $this->getJson(self::URI)->assertForbidden();
        $this->getJson(self::URI . '/' . $rule->id)->assertForbidden();
    }

    public function testViewAllListsEveryRule(): void
    {
        $unmapped = AlertRule::factory()->create();
        $mapped = AlertRule::factory()->create();
        $mapped->devices()->attach(Device::factory()->create()->device_id);
        Sanctum::actingAs($this->userWithPermissions(['alert-rule.viewAll']));

        $this->assertEqualsCanonicalizing([(string) $unmapped->id, (string) $mapped->id], $this->listIds("filter[id][in]=$unmapped->id,$mapped->id"));
    }

    public function testViewPermissionOnlyListsRulesMappedToAccessibleDevices(): void
    {
        $device = Device::factory()->create();
        $grouped = Device::factory()->create();
        $located = Device::factory()->create(['location_id' => Location::factory()->create()->id]);
        $group = DeviceGroup::factory()->create();
        $group->devices()->attach($grouped->device_id);

        $byDevice = AlertRule::factory()->create();
        $byDevice->devices()->attach($device->device_id);
        $byGroup = AlertRule::factory()->create();
        $byGroup->groups()->attach($group->id);
        $byLocation = AlertRule::factory()->create();
        $byLocation->locations()->attach($located->location_id);
        $hidden = AlertRule::factory()->create();
        $hidden->devices()->attach(Device::factory()->create()->device_id);
        $unmapped = AlertRule::factory()->create();

        $user = $this->userWithPermissions(['alert-rule.view']);
        $user->devicesOwned()->attach([$device->device_id, $grouped->device_id, $located->device_id]);
        Sanctum::actingAs($user);

        $all = implode(',', [$byDevice->id, $byGroup->id, $byLocation->id, $hidden->id, $unmapped->id]);
        $this->assertEqualsCanonicalizing(
            [(string) $byDevice->id, (string) $byGroup->id, (string) $byLocation->id],
            $this->listIds("filter[id][in]=$all"),
        );
        $this->getJson(self::URI . '/' . $byDevice->id)->assertOk();
        $this->getJson(self::URI . '/' . $hidden->id)->assertForbidden();
        $this->getJson(self::URI . '/' . $unmapped->id)->assertForbidden();
    }

    public function testMappingRelationships(): void
    {
        $rule = AlertRule::factory()->create();
        $device = Device::factory()->create();
        $group = DeviceGroup::factory()->create();
        $location = Location::factory()->create();
        $rule->devices()->attach($device->device_id);
        $rule->groups()->attach($group->id);
        $rule->locations()->attach($location->id);
        Device::factory()->create();
        DeviceGroup::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->assertSame([(string) $device->device_id], $this->listIds('', self::URI . "/$rule->id/devices"));
        $this->assertSame([(string) $group->id], $this->listIds('', self::URI . "/$rule->id/groups"));
        $this->assertSame([(string) $location->id], $this->listIds('', self::URI . "/$rule->id/locations"));
    }

    public function testDevicesRelationshipOnlyListsAccessibleDevices(): void
    {
        $rule = AlertRule::factory()->create();
        $visible = Device::factory()->create();
        $rule->devices()->attach([$visible->device_id, Device::factory()->create()->device_id]);

        $user = $this->userWithPermissions(['alert-rule.view', 'device.view']);
        $user->devicesOwned()->attach($visible->device_id);
        Sanctum::actingAs($user);

        $this->assertSame([(string) $visible->device_id], $this->listIds('', self::URI . "/$rule->id/devices"));
    }

    public function testTemplateAndOperationRelationships(): void
    {
        $operation = AlertOperation::create(['name' => 'Escalate']);
        $template = AlertTemplate::factory()->create();
        $rule = AlertRule::factory()->create(['alert_operation_id' => $operation->id]);
        AlertTemplateMap::create(['alert_rule_id' => $rule->id, 'alert_templates_id' => $template->id]);
        $bare = AlertRule::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . "/$rule->id/alert-template")->assertOk()
            ->assertJsonPath('data.type', 'alert-templates')
            ->assertJsonPath('data.id', (string) $template->id);
        $this->getJson(self::URI . "/$rule->id/alert-operation")->assertOk()
            ->assertJsonPath('data.type', 'alert-operations')
            ->assertJsonPath('data.id', (string) $operation->id);
        $this->getJson(self::URI . "/$bare->id/alert-template")->assertOk()->assertJsonPath('data', null);
        $this->getJson(self::URI . "/$bare->id/alert-operation")->assertOk()->assertJsonPath('data', null);

        $this->getJson(self::URI . "/$rule->id?include=alertTemplate,alertOperation")->assertOk()
            ->assertJsonPath('data.relationships.alertTemplate.data.id', (string) $template->id)
            ->assertJsonPath('data.relationships.alertOperation.data.id', (string) $operation->id)
            ->assertJsonCount(2, 'included');
        $this->assertSame([(string) $rule->id], $this->listIds("filter[id][in]=$rule->id,$bare->id&filter[alertOperation]=$operation->id"));
    }

    public function testIncludedTemplateRequiresTemplateAccess(): void
    {
        $rule = AlertRule::factory()->create();
        AlertTemplateMap::create(['alert_rule_id' => $rule->id, 'alert_templates_id' => AlertTemplate::factory()->create()->id]);
        Sanctum::actingAs($this->userWithPermissions(['alert-rule.viewAll']));

        $this->getJson(self::URI . "/$rule->id?include=alertTemplate")->assertOk()->assertJsonMissingPath('included');
        $this->getJson(self::URI . "/$rule->id/alert-template")->assertForbidden();
    }

    public function testRelationshipsRequireAccessToTheRule(): void
    {
        $rule = AlertRule::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['device.viewAll', 'alert-template.view']));

        $this->getJson(self::URI . "/$rule->id/devices")->assertForbidden();
        $this->getJson(self::URI . "/$rule->id/alert-template")->assertForbidden();
    }

    public function testReplaceIsNotAllowed(): void
    {
        $rule = AlertRule::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->putJson(self::URI . '/' . $rule->id, [])->assertStatus(405);

        $this->assertModelExists($rule);
    }

    public function testDelete(): void
    {
        $rule = AlertRule::factory()->create();
        $device = Device::factory()->create();
        $rule->devices()->attach($device->device_id);
        $alert = Alert::factory()->create(['rule_id' => $rule->id, 'device_id' => $device->device_id]);
        Sanctum::actingAs($this->userWithPermissions(['alert-rule.viewAll', 'alert-rule.delete']));

        $this->delete(self::URI . '/' . $rule->id)->assertNoContent();

        $this->assertModelMissing($rule);
        $this->assertModelMissing($alert);
        $this->assertDatabaseMissing('alert_device_map', ['rule_id' => $rule->id]);
        $this->delete(self::URI . '/' . $rule->id)->assertNotFound();
    }

    public function testDeleteNeedsPermissionAndAccessToTheRule(): void
    {
        $rule = AlertRule::factory()->create();
        $rule->devices()->attach(Device::factory()->create()->device_id);

        $updater = $this->userWithPermissions(['alert-rule.viewAll', 'alert-rule.update']);
        $limited = $this->userWithPermissions(['alert-rule.view', 'alert-rule.delete']);

        foreach ([$updater, $limited] as $user) {
            Sanctum::actingAs($user);
            $this->delete(self::URI . '/' . $rule->id)->assertForbidden();
        }

        $this->assertModelExists($rule);
    }

    public function testListQueriesDoNotGrowWithRules(): void
    {
        $ids = AlertRule::factory()->count(5)->create()->pluck('id')->implode(',');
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
        $rule = AlertRule::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $data = $this->getJson(self::URI . '/' . $rule->id)->assertOk()->json('data');

        $this->assertSame(['id', 'type', 'attributes', 'relationships', 'links'], array_keys($data));
        $this->assertSame([
            'name', 'severity', 'isEnabled', 'notes', 'procedureUrl', 'builder', 'query', 'isQueryOverridden', 'isInverted', 'isMuted',
            'isRecoveryNotificationEnabled', 'isAcknowledgementNotificationEnabled', 'isMappingInverted', 'isNotifiedPerEntity', 'maximumEntities',
        ], array_keys($data['attributes']));
        $this->assertSame(['devices', 'groups', 'locations', 'alertTemplate', 'alertOperation'], array_keys($data['relationships']));
    }

    /**
     * @return array<string, mixed>
     */
    private function builder(string $value = '0'): array
    {
        return ['condition' => 'AND', 'rules' => [['id' => 'devices.status', 'field' => 'devices.status', 'type' => 'integer', 'input' => 'number', 'operator' => 'equal', 'value' => $value]], 'valid' => true];
    }

    /**
     * @param  list<int>  $ids
     * @return array{data: list<array{type: string, id: string}>}
     */
    private function linkage(string $type, array $ids): array
    {
        return ['data' => array_map(fn (int $id): array => ['type' => $type, 'id' => (string) $id], $ids)];
    }

    public function testCreate(): void
    {
        $device = Device::factory()->create();
        $group = DeviceGroup::factory()->create();
        $location = Location::factory()->create();
        $template = AlertTemplate::factory()->create();
        $operation = AlertOperation::create(['name' => 'Escalate']);
        Sanctum::actingAs($this->userWithPermissions(['alert-rule.create']));

        $response = $this->send('POST', self::URI, [
            'type' => 'alert-rules',
            'attributes' => ['name' => 'Created down', 'severity' => 'critical', 'builder' => $this->builder(), 'isMuted' => true, 'notes' => 'Check power', 'maximumEntities' => 3],
            'relationships' => [
                'devices' => $this->linkage('devices', [$device->device_id]),
                'groups' => $this->linkage('device-groups', [$group->id]),
                'locations' => $this->linkage('locations', [$location->id]),
                'alertTemplate' => ['data' => ['type' => 'alert-templates', 'id' => (string) $template->id]],
                'alertOperation' => ['data' => ['type' => 'alert-operations', 'id' => (string) $operation->id]],
            ],
        ])->assertCreated();

        $rule = AlertRule::where('name', 'Created down')->firstOrFail();
        $response->assertHeader('Location', route('api.v1.alert-rules.show', $rule->id))
            ->assertJsonPath('data.id', (string) $rule->id)
            ->assertJsonPath('data.attributes.severity', 'critical')
            ->assertJsonPath('data.attributes.isEnabled', true)
            ->assertJsonPath('data.attributes.isMuted', true)
            ->assertJsonPath('data.attributes.isQueryOverridden', false)
            ->assertJsonPath('data.attributes.builder', $this->builder())
            ->assertJsonPath('data.attributes.notes', 'Check power')
            ->assertJsonPath('data.attributes.maximumEntities', 3);
        $this->assertStringContainsString('devices.status = 0', $rule->query);
        $this->assertSame([$device->device_id], $rule->devices()->pluck('devices.device_id')->all());
        $this->assertSame([$group->id], $rule->groups()->pluck('device_groups.id')->all());
        $this->assertSame([$location->id], $rule->locations()->pluck('locations.id')->all());
        $this->assertSame($template->id, $rule->alertTemplate?->id);
        $this->assertSame($operation->id, $rule->alert_operation_id);
    }

    public function testCreateWithAnOverriddenQuery(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->send('POST', self::URI, [
            'type' => 'alert-rules',
            'attributes' => ['name' => 'Created raw', 'severity' => 'warning', 'isEnabled' => false, 'isQueryOverridden' => true, 'query' => 'SELECT * FROM devices WHERE devices.device_id = ? AND devices.status = 0'],
        ])->assertCreated()
            ->assertJsonPath('data.attributes.isQueryOverridden', true)
            ->assertJsonPath('data.attributes.isEnabled', false)
            ->assertJsonPath('data.attributes.builder', [])
            ->assertJsonPath('data.attributes.query', 'SELECT * FROM devices WHERE devices.device_id = ? AND devices.status = 0');
    }

    public function testCreateValidation(): void
    {
        AlertRule::factory()->create(['name' => 'Taken']);
        Sanctum::actingAs(User::factory()->admin()->create());
        $pointers = fn (array $attributes, array $relationships = []): array => array_column(array_column(
            $this->send('POST', self::URI, ['type' => 'alert-rules', 'attributes' => $attributes, ...($relationships ? ['relationships' => $relationships] : [])])->assertStatus(422)->json('errors'), 'source'), 'pointer');
        $valid = ['name' => 'Invalid', 'severity' => 'ok', 'builder' => $this->builder()];

        $this->assertEqualsCanonicalizing(['/data/attributes/name', '/data/attributes/severity'], $pointers([]));
        $this->assertSame(['/data/attributes/name'], $pointers(['name' => 'Taken'] + $valid));
        $this->assertSame(['/data/attributes/severity'], $pointers(['severity' => 'fatal'] + $valid));
        $this->assertSame(['/data/attributes/builder'], $pointers(['name' => 'Invalid', 'severity' => 'ok']));
        $this->assertSame(['/data/attributes/builder'], $pointers(['builder' => ['condition' => 'AND', 'rules' => []]] + $valid));
        $this->assertSame(['/data/attributes/query'], $pointers(['query' => 'SELECT 1'] + $valid));
        $this->assertSame(['/data/attributes/query'], $pointers(['name' => 'Invalid', 'severity' => 'ok', 'isQueryOverridden' => true]));
        $this->assertSame(['/data/attributes/isMappingInverted'], $pointers(['isMappingInverted' => true] + $valid));
        $this->assertSame(['/data/attributes/maximumEntities'], $pointers(['maximumEntities' => 0] + $valid));
        $this->assertSame(['/data/relationships/alertTemplate/data'], $pointers($valid, ['alertTemplate' => ['data' => [['type' => 'alert-templates', 'id' => '1']]]]));
        $this->assertSame(['/data/relationships/devices/data'], $pointers($valid, ['devices' => ['data' => null]]));
        $this->assertSame(['/data/relationships/devices'], $pointers($valid, ['devices' => ['meta' => []]]));

        $this->send('POST', self::URI, ['type' => 'alert-rules', 'attributes' => $valid, 'relationships' => ['devices' => $this->linkage('devices', [99999999])]])->assertNotFound();
        $this->assertFalse(AlertRule::where('name', 'Invalid')->exists());
    }

    public function testUpdateOnlyChangesWhatIsSent(): void
    {
        $device = Device::factory()->create();
        $template = AlertTemplate::factory()->create();
        $rule = AlertRule::factory()->create(['name' => 'Before', 'severity' => 'warning', 'builder' => $this->builder(), 'query' => 'original', 'extra' => ['mute' => true, 'count' => 5]]);
        $rule->devices()->attach($device->device_id);
        AlertTemplateMap::create(['alert_rule_id' => $rule->id, 'alert_templates_id' => $template->id]);
        Sanctum::actingAs($this->userWithPermissions(['alert-rule.viewAll', 'alert-rule.update']));
        $uri = self::URI . '/' . $rule->id;
        $id = (string) $rule->id;

        $this->send('PATCH', $uri, ['type' => 'alert-rules', 'id' => $id, 'attributes' => ['name' => 'After', 'isInverted' => true]])
            ->assertOk()
            ->assertJsonPath('data.attributes.name', 'After')
            ->assertJsonPath('data.attributes.severity', 'warning')
            ->assertJsonPath('data.attributes.query', 'original')
            ->assertJsonPath('data.attributes.isMuted', true)
            ->assertJsonPath('data.attributes.isInverted', true);
        $rule->refresh();
        $this->assertSame(5, $rule->extra['count']);
        $this->assertSame([$device->device_id], $rule->devices()->pluck('devices.device_id')->all());
        $this->assertSame($template->id, $rule->alertTemplate?->id);

        // the same name is not a duplicate of itself
        $this->send('PATCH', $uri, ['type' => 'alert-rules', 'id' => $id, 'attributes' => ['name' => 'After', 'builder' => $this->builder('1')]])->assertOk();
        $this->assertStringContainsString('devices.status = 1', $rule->refresh()->query);

        $this->send('PATCH', $uri, ['type' => 'alert-rules', 'id' => $id, 'relationships' => ['devices' => ['data' => []], 'alertTemplate' => ['data' => null]]])->assertOk();
        $this->assertSame([], $rule->devices()->pluck('devices.device_id')->all());
        $this->assertNull($rule->refresh()->alertTemplate);

        $this->send('PATCH', $uri, ['type' => 'alert-rules', 'id' => $id, 'attributes' => ['isMappingInverted' => true]])
            ->assertStatus(422)->assertJsonPath('errors.0.source.pointer', '/data/attributes/isMappingInverted');
        $this->send('PATCH', $uri, ['type' => 'alert-rules', 'id' => $id, 'attributes' => ['query' => 'SELECT 1']])->assertStatus(422);
        $this->send('PATCH', $uri, ['type' => 'alert-rules', 'id' => $id, 'attributes' => ['isQueryOverridden' => true, 'query' => 'SELECT 1']])
            ->assertOk()->assertJsonPath('data.attributes.query', 'SELECT 1')->assertJsonPath('data.attributes.builder', $this->builder('1'));
        $this->send('PATCH', $uri, ['type' => 'alert-rules', 'id' => $id, 'attributes' => ['isQueryOverridden' => false]])->assertOk();
        $this->assertStringContainsString('devices.status = 1', $rule->refresh()->query);
    }

    public function testDisablingARuleClearsItsAlerts(): void
    {
        $rule = AlertRule::factory()->create(['disabled' => 0]);
        $alert = Alert::factory()->create(['rule_id' => $rule->id, 'device_id' => Device::factory()->create()->device_id, 'state' => AlertState::ACTIVE, 'open' => 1]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->send('PATCH', self::URI . '/' . $rule->id, ['type' => 'alert-rules', 'id' => (string) $rule->id, 'attributes' => ['isEnabled' => false]])
            ->assertOk()->assertJsonPath('data.attributes.isEnabled', false);

        $this->assertSame(AlertState::CLEAR, $alert->refresh()->state);
    }

    public function testWritesNeedTheirPermission(): void
    {
        $rule = AlertRule::factory()->create(['name' => 'Kept']);
        $hidden = AlertRule::factory()->create(['name' => 'Hidden']);
        $hidden->devices()->attach(Device::factory()->create()->device_id);
        $create = ['type' => 'alert-rules', 'attributes' => ['name' => 'Denied', 'severity' => 'ok', 'builder' => $this->builder()]];
        $update = fn (AlertRule $rule): array => ['type' => 'alert-rules', 'id' => (string) $rule->id, 'attributes' => ['name' => 'Changed']];

        $updater = $this->userWithPermissions(['alert-rule.viewAll', 'alert-rule.update']);
        $creator = $this->userWithPermissions(['alert-rule.viewAll', 'alert-rule.create']);
        $limited = $this->userWithPermissions(['alert-rule.view', 'alert-rule.update']);

        Sanctum::actingAs($updater);
        $this->send('POST', self::URI, $create)->assertForbidden();

        Sanctum::actingAs($creator);
        $this->send('PATCH', self::URI . '/' . $rule->id, $update($rule))->assertForbidden();

        // updating needs access to the rule
        Sanctum::actingAs($limited);
        $this->send('PATCH', self::URI . '/' . $hidden->id, $update($hidden))->assertForbidden();

        $this->assertSame('Kept', $rule->refresh()->name);
        $this->assertSame('Hidden', $hidden->refresh()->name);
        $this->assertFalse(AlertRule::where('name', 'Denied')->exists());
    }
}
