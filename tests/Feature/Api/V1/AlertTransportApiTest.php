<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\LibrenmsConfig;
use App\Models\AlertTransportGroup;
use App\Models\AlertOperationTransportMap;
use App\Models\AlertOperation;
use App\Models\AlertTransport;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;

final class AlertTransportApiTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string URI = '/api/v1/alert-transports';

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
        $transport = AlertTransport::factory()->api(url: 'https://example.com/hook', username: 'librenms', password: 'secret')
            ->create(['transport_name' => 'Webhook', 'is_default' => 1]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $transport->transport_id)
            ->assertOk()
            ->assertJsonPath('data.id', (string) $transport->transport_id)
            ->assertJsonPath('data.type', 'alert-transports')
            ->assertJsonPath('data.attributes.name', 'Webhook')
            ->assertJsonPath('data.attributes.transportType', 'api')
            ->assertJsonPath('data.attributes.isDefault', true)
            ->assertJsonPath('data.attributes.configuration.api-url', 'https://example.com/hook')
            ->assertJsonPath('data.attributes.configuration.api-auth-username', 'librenms')
            ->assertJsonMissingPath('data.attributes.transport_config')
            ->assertJsonMissingPath('data.relationships')
            ->assertJsonPath('data.links.self', route('api.v1.alert-transports.show', $transport->transport_id));
    }

    public function testPasswordsAreNeverReturned(): void
    {
        $transport = AlertTransport::factory()->api(password: 'secret-password')->create();
        $transport->transport_config = [...$transport->transport_config, 'not-a-setting' => 'secret-leftover'];
        $transport->save();
        Sanctum::actingAs(User::factory()->admin()->create());

        $show = $this->getJson(self::URI . '/' . $transport->transport_id)->assertOk()
            ->assertJsonMissingPath('data.attributes.configuration.api-auth-password')
            ->assertJsonMissingPath('data.attributes.configuration.not-a-setting');
        $this->assertStringNotContainsString('secret-', $show->getContent());

        $list = $this->getJson(self::URI . "?filter[id]=$transport->transport_id")->assertOk();
        $this->assertStringNotContainsString('secret-', $list->getContent());
    }

    public function testConfigurationIsAnObjectWhenEmpty(): void
    {
        $empty = AlertTransport::factory()->create();
        $unknown = AlertTransport::factory()->create(['transport_type' => 'gone']);
        $unknown->transport_config = ['key' => 'value'];
        $unknown->save();
        Sanctum::actingAs(User::factory()->admin()->create());

        foreach ([$empty, $unknown] as $transport) {
            $content = $this->getJson(self::URI . '/' . $transport->transport_id)->assertOk()->getContent();
            $this->assertStringContainsString('"configuration":{}', (string) $content);
        }
    }

    public function testFilterAndSort(): void
    {
        $b = AlertTransport::factory()->api()->create(['transport_name' => 'B transport', 'is_default' => 1]);
        $a = AlertTransport::factory()->create(['transport_name' => 'A transport']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $ids = "filter[id][in]=$a->transport_id,$b->transport_id";
        $this->assertSame([(string) $a->transport_id], $this->listIds("$ids&filter[name]=A%20transport"));
        $this->assertSame([(string) $b->transport_id], $this->listIds("$ids&filter[transportType]=api"));
        $this->assertSame([(string) $b->transport_id], $this->listIds("$ids&filter[isDefault]=true"));
        $this->assertSame([(string) $b->transport_id], $this->listIds("$ids&filter[search]=b%20trans"));
        $this->assertSame([(string) $a->transport_id, (string) $b->transport_id], $this->listIds("$ids&sort=name"));
        $this->assertSame([(string) $b->transport_id, (string) $a->transport_id], $this->listIds("$ids&sort=-name"));
        $this->assertSame([(string) $b->transport_id, (string) $a->transport_id], $this->listIds("$ids&sort=transportType"));
        $this->getJson(self::URI . '?sort=configuration')->assertStatus(400);
        $this->getJson(self::URI . '?filter[configuration]=x')->assertStatus(400);
    }

    public function testViewPermissionIsRequired(): void
    {
        $transport = AlertTransport::factory()->create();
        Sanctum::actingAs($this->userWithPermissions([]));

        $this->getJson(self::URI)->assertForbidden();
        $this->getJson(self::URI . '/' . $transport->transport_id)->assertForbidden();
    }

    public function testViewPermissionListsEveryTransport(): void
    {
        $a = AlertTransport::factory()->create();
        $b = AlertTransport::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['alert-transport.view']));

        $this->assertEqualsCanonicalizing(
            [(string) $a->transport_id, (string) $b->transport_id],
            $this->listIds("filter[id][in]=$a->transport_id,$b->transport_id"),
        );
        $this->getJson(self::URI . '/' . $a->transport_id)->assertOk();
    }

    public function testOtherTransportPermissionsListNothing(): void
    {
        $transport = AlertTransport::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['alert-transport.update']));

        $this->assertSame([], $this->listIds("filter[id]=$transport->transport_id"));
        $this->getJson(self::URI . '/' . $transport->transport_id)->assertForbidden();
    }

    public function testReplaceIsNotAllowed(): void
    {
        $transport = AlertTransport::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->putJson(self::URI . '/' . $transport->transport_id, [])->assertStatus(405);

        $this->assertModelExists($transport);
    }

    public function testDeleteRemovesTheTransportFromOperationsAndGroups(): void
    {
        $transport = AlertTransport::factory()->create();
        $group = AlertTransportGroup::create(['transport_group_name' => 'On call']);
        $group->transports()->attach($transport->transport_id);
        $operation = AlertOperation::create(['name' => 'Escalate']);
        $operation->replaceSegments([
            ['escalation_step_from' => 1, 'escalation_step_to' => null, 'start_in_seconds' => 0, 'step_duration_seconds' => 300, 'transports' => [$transport->transport_id], 'transport_groups' => [$group->transport_group_id]],
        ]);

        // permissions can't be assigned after actingAs(), it changes the default guard
        $updater = $this->userWithPermissions(['alert-transport.view', 'alert-transport.update']);
        $deleter = $this->userWithPermissions(['alert-transport.delete']);

        Sanctum::actingAs($updater);
        $this->delete(self::URI . '/' . $transport->transport_id)->assertForbidden();
        $this->assertModelExists($transport);

        Sanctum::actingAs($deleter);
        $this->delete(self::URI . '/' . $transport->transport_id)->assertNoContent();
        $this->assertModelMissing($transport);
        $this->assertDatabaseMissing('transport_group_transport', ['transport_id' => $transport->transport_id]);
        $segment = $operation->segments()->firstOrFail();
        $this->assertSame(0, $segment->transportSingles()->count());
        $this->assertSame(['group'], AlertOperationTransportMap::where('segment_id', $segment->id)->pluck('target_type')->all());
    }

    public function testListQueriesDoNotGrowWithTransports(): void
    {
        $ids = AlertTransport::factory()->count(5)->create()->pluck('transport_id')->implode(',');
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
        $transport = AlertTransport::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $data = $this->getJson(self::URI . '/' . $transport->transport_id)->assertOk()->json('data');

        $this->assertSame(['id', 'type', 'attributes', 'links'], array_keys($data));
        $this->assertSame(['name', 'transportType', 'isDefault', 'configuration'], array_keys($data['attributes']));
    }

    public function testCreate(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['alert-transport.create']));

        $response = $this->send('POST', self::URI, [
            'type' => 'alert-transports',
            'attributes' => [
                'name' => 'Webhook',
                'transportType' => 'api',
                'isDefault' => true,
                'configuration' => ['api-method' => 'POST', 'api-url' => 'https://example.com/hook', 'api-as-form' => true, 'api-auth-password' => 'secret-password'],
            ],
        ])->assertCreated();

        $transport = AlertTransport::where('transport_name', 'Webhook')->firstOrFail();
        $response->assertHeader('Location', route('api.v1.alert-transports.show', $transport->transport_id))
            ->assertJsonPath('data.id', (string) $transport->transport_id)
            ->assertJsonPath('data.attributes.transportType', 'api')
            ->assertJsonPath('data.attributes.isDefault', true)
            ->assertJsonPath('data.attributes.configuration.api-url', 'https://example.com/hook')
            ->assertJsonMissingPath('data.attributes.configuration.api-auth-password');
        $this->assertStringNotContainsString('secret-password', (string) $response->getContent());
        $this->assertSame('secret-password', $transport->transport_config['api-auth-password']);
        $this->assertSame('on', $transport->transport_config['api-as-form']);
        $this->assertNull($transport->transport_config['api-body']);
    }

    public function testCreateValidation(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $pointers = fn (array $attributes): array => array_column(array_column(
            $this->send('POST', self::URI, ['type' => 'alert-transports', 'attributes' => $attributes])->assertStatus(422)->json('errors'), 'source'), 'pointer');

        $this->assertEqualsCanonicalizing(['/data/attributes/name', '/data/attributes/transportType'], $pointers([]));
        $this->assertSame(['/data/attributes/transportType'], $pointers(['name' => 'Bad type', 'transportType' => 'carrier-pigeon']));
        $this->assertSame(['/data/attributes/name'], $pointers(['name' => str_repeat('n', 31), 'transportType' => 'api', 'configuration' => ['api-method' => 'POST', 'api-url' => 'https://example.com']]));
        $this->assertEqualsCanonicalizing(['/data/attributes/configuration/api-method', '/data/attributes/configuration/api-url'], $pointers(['name' => 'No settings', 'transportType' => 'api']));
        $this->assertSame(['/data/attributes/configuration/api-url'], $pointers(['name' => 'Bad url', 'transportType' => 'api', 'configuration' => ['api-method' => 'POST', 'api-url' => 'nope']]));
        $this->assertSame(['/data/attributes/configuration/nope'], $pointers(['name' => 'Unknown', 'transportType' => 'api', 'configuration' => ['api-method' => 'POST', 'api-url' => 'https://example.com', 'nope' => 1]]));
        $this->assertSame(['/data/relationships'], array_column(array_column($this->send('POST', self::URI, [
            'type' => 'alert-transports',
            'attributes' => ['name' => 'Rel', 'transportType' => 'api', 'configuration' => ['api-method' => 'POST', 'api-url' => 'https://example.com']],
            'relationships' => ['alertRules' => ['data' => []]],
        ])->assertStatus(422)->json('errors'), 'source'), 'pointer'));

        $this->assertSame(0, AlertTransport::whereIn('transport_name', ['Bad type', 'No settings', 'Bad url', 'Unknown', 'Rel'])->count());
    }

    public function testUpdateKeepsSettingsThatAreNotSent(): void
    {
        $transport = AlertTransport::factory()->api(method: 'GET', url: 'https://example.com/old', username: 'librenms', password: 'secret-password')->create(['transport_name' => 'Before']);
        Sanctum::actingAs($this->userWithPermissions(['alert-transport.update']));
        $uri = self::URI . '/' . $transport->transport_id;
        $id = (string) $transport->transport_id;

        $this->send('PATCH', $uri, ['type' => 'alert-transports', 'id' => $id, 'attributes' => ['name' => 'After']])
            ->assertOk()
            ->assertJsonPath('data.attributes.name', 'After')
            ->assertJsonPath('data.attributes.configuration.api-url', 'https://example.com/old');
        $this->assertSame('secret-password', $transport->refresh()->transport_config['api-auth-password']);

        $this->send('PATCH', $uri, ['type' => 'alert-transports', 'id' => $id, 'attributes' => ['configuration' => ['api-url' => 'https://example.com/new']]])
            ->assertOk()
            ->assertJsonPath('data.attributes.configuration.api-url', 'https://example.com/new')
            ->assertJsonPath('data.attributes.configuration.api-auth-username', 'librenms');
        $this->assertSame('secret-password', $transport->refresh()->transport_config['api-auth-password']);

        $this->send('PATCH', $uri, ['type' => 'alert-transports', 'id' => $id, 'attributes' => ['configuration' => ['api-auth-password' => 'secret-new']]])->assertOk();
        $this->assertSame('secret-new', $transport->refresh()->transport_config['api-auth-password']);

        $this->send('PATCH', $uri, ['type' => 'alert-transports', 'id' => $id, 'attributes' => ['configuration' => ['api-url' => 'nope']]])
            ->assertStatus(422)->assertJsonPath('errors.0.source.pointer', '/data/attributes/configuration/api-url');
        $this->assertSame('https://example.com/new', $transport->refresh()->transport_config['api-url']);
    }

    public function testChangingTheTypeStartsFromEmptySettings(): void
    {
        $transport = AlertTransport::factory()->create(['transport_type' => 'mail']);
        $transport->transport_config = ['mail-contact' => 'email', 'email' => 'noc@example.com'];
        $transport->save();
        Sanctum::actingAs(User::factory()->admin()->create());
        $uri = self::URI . '/' . $transport->transport_id;
        $id = (string) $transport->transport_id;

        $this->send('PATCH', $uri, ['type' => 'alert-transports', 'id' => $id, 'attributes' => ['transportType' => 'api']])
            ->assertStatus(422)->assertJsonPath('errors.0.source.pointer', '/data/attributes/configuration/api-method');
        $this->assertSame('mail', $transport->refresh()->transport_type);

        $this->send('PATCH', $uri, ['type' => 'alert-transports', 'id' => $id, 'attributes' => ['transportType' => 'api', 'configuration' => ['api-method' => 'POST', 'api-url' => 'https://example.com']]])
            ->assertOk()->assertJsonPath('data.attributes.transportType', 'api');
        $this->assertArrayNotHasKey('email', $transport->refresh()->transport_config);
    }

    public function testBlankOptionalSettingsAreNotValidated(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $configuration = ['telegram-chat-id' => '1234', 'message-thread-id' => null, 'telegram-token' => 'secret-token', 'telegram-format' => null];

        $this->send('POST', self::URI, ['type' => 'alert-transports', 'attributes' => ['name' => 'Telegram', 'transportType' => 'telegram', 'configuration' => $configuration]])
            ->assertCreated()
            ->assertJsonPath('data.attributes.configuration.telegram-chat-id', '1234');
    }

    public function testSettingsThatDoNotApplyAreNotStored(): void
    {
        $transport = AlertTransport::factory()->create(['transport_type' => 'mail']);
        $transport->transport_config = ['mail-contact' => 'email', 'email' => 'noc@example.com'];
        $transport->save();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->send('PATCH', self::URI . '/' . $transport->transport_id, [
            'type' => 'alert-transports',
            'id' => (string) $transport->transport_id,
            'attributes' => ['configuration' => ['mail-contact' => 'role', 'role' => 'admin']],
        ])->assertOk();

        $config = $transport->refresh()->transport_config;
        $this->assertSame('admin', $config['role']);
        $this->assertNull($config['email']);
    }

    public function testWritesNeedTheirPermission(): void
    {
        $transport = AlertTransport::factory()->create(['transport_name' => 'Kept']);
        $create = ['type' => 'alert-transports', 'attributes' => ['name' => 'Denied', 'transportType' => 'api', 'configuration' => ['api-method' => 'POST', 'api-url' => 'https://example.com']]];
        $update = ['type' => 'alert-transports', 'id' => (string) $transport->transport_id, 'attributes' => ['name' => 'Changed']];

        $updater = $this->userWithPermissions(['alert-transport.view', 'alert-transport.update']);
        $creator = $this->userWithPermissions(['alert-transport.view', 'alert-transport.create']);

        Sanctum::actingAs($updater);
        $this->send('POST', self::URI, $create)->assertForbidden();

        Sanctum::actingAs($creator);
        $this->send('PATCH', self::URI . '/' . $transport->transport_id, $update)->assertForbidden();

        $this->assertSame('Kept', $transport->refresh()->transport_name);
        $this->assertFalse(AlertTransport::where('transport_name', 'Denied')->exists());
    }
}
