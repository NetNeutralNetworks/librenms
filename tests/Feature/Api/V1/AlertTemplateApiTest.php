<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\LibrenmsConfig;
use App\Models\AlertRule;
use App\Models\AlertTemplate;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;

final class AlertTemplateApiTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string URI = '/api/v1/alert-templates';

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
        $template = AlertTemplate::factory()->create([
            'name' => 'Default',
            'template' => '{{ $alert->title }}',
            'title' => 'Alert',
            'title_rec' => 'Recovered',
        ]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $template->id)
            ->assertOk()
            ->assertJsonPath('data.id', (string) $template->id)
            ->assertJsonPath('data.type', 'alert-templates')
            ->assertJsonPath('data.attributes.name', 'Default')
            ->assertJsonPath('data.attributes.template', '{{ $alert->title }}')
            ->assertJsonPath('data.attributes.title', 'Alert')
            ->assertJsonPath('data.attributes.recoveryTitle', 'Recovered')
            ->assertJsonMissingPath('data.attributes.title_rec')
            ->assertJsonPath('data.links.self', route('api.v1.alert-templates.show', $template->id))
            ->assertJsonPath('data.relationships.alertRules.links.related', route('api.v1.alert-templates.alertRules', $template->id))
            ->assertJsonMissingPath('data.relationships.alertRules.data');
    }

    public function testFilterAndSort(): void
    {
        $b = AlertTemplate::factory()->create(['name' => 'B template']);
        $a = AlertTemplate::factory()->create(['name' => 'A template']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $ids = "filter[id][in]=$a->id,$b->id";
        $this->assertSame([(string) $a->id], $this->listIds("$ids&filter[name]=A%20template"));
        $this->assertSame([(string) $b->id], $this->listIds("$ids&filter[search]=b%20temp"));
        $this->assertSame([(string) $a->id, (string) $b->id], $this->listIds("$ids&sort=name"));
        $this->assertSame([(string) $b->id, (string) $a->id], $this->listIds("$ids&sort=-name"));
        $this->getJson(self::URI . '?sort=title')->assertStatus(400);
        $this->getJson(self::URI . '?filter[template]=x')->assertStatus(400);
    }

    public function testViewPermissionIsRequired(): void
    {
        $template = AlertTemplate::factory()->create();
        Sanctum::actingAs($this->userWithPermissions([]));

        $this->getJson(self::URI)->assertForbidden();
        $this->getJson(self::URI . '/' . $template->id)->assertForbidden();
    }

    public function testViewPermissionListsEveryTemplate(): void
    {
        $a = AlertTemplate::factory()->create();
        $b = AlertTemplate::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['alert-template.view']));

        $this->assertEqualsCanonicalizing([(string) $a->id, (string) $b->id], $this->listIds("filter[id][in]=$a->id,$b->id"));
        $this->getJson(self::URI . '/' . $a->id)->assertOk();
    }

    public function testOtherTemplatePermissionsListNothing(): void
    {
        $template = AlertTemplate::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['alert-template.update']));

        $this->assertSame([], $this->listIds("filter[id]=$template->id"));
        $this->getJson(self::URI . '/' . $template->id)->assertForbidden();
    }

    public function testRulesRelationshipOnlyListsAccessibleRules(): void
    {
        $template = AlertTemplate::factory()->create();
        $device = Device::factory()->create();
        $visible = AlertRule::factory()->create();
        $visible->devices()->attach($device->device_id);
        $hidden = AlertRule::factory()->create();
        $other = AlertRule::factory()->create();
        $other->devices()->attach($device->device_id);
        $template->alertRules()->attach([$visible->id, $hidden->id]);

        $user = $this->userWithPermissions(['alert-template.view', 'alert-rule.view']);
        $user->devicesOwned()->attach($device->device_id);

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->assertEqualsCanonicalizing([(string) $visible->id, (string) $hidden->id], $this->listIds('', self::URI . "/$template->id/alert-rules"));

        Sanctum::actingAs($user);
        $this->assertSame([(string) $visible->id], $this->listIds('', self::URI . "/$template->id/alert-rules"));
    }

    public function testRulesRelationshipRequiresAccessToTheTemplate(): void
    {
        $template = AlertTemplate::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['alert-rule.viewAll']));

        $this->getJson(self::URI . "/$template->id/alert-rules")->assertForbidden();
    }

    public function testReplaceIsNotAllowed(): void
    {
        $template = AlertTemplate::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->putJson(self::URI . '/' . $template->id, [])->assertStatus(405);

        $this->assertModelExists($template);
    }

    public function testDelete(): void
    {
        $template = AlertTemplate::factory()->create();
        $rule = AlertRule::factory()->create();
        $template->alertRules()->attach($rule->id);

        // permissions can't be assigned after actingAs(), it changes the default guard
        $updater = $this->userWithPermissions(['alert-template.view', 'alert-template.update']);
        $deleter = $this->userWithPermissions(['alert-template.delete']);

        Sanctum::actingAs($updater);
        $this->delete(self::URI . '/' . $template->id)->assertForbidden();
        $this->assertModelExists($template);

        Sanctum::actingAs($deleter);
        $this->delete(self::URI . '/' . $template->id)->assertNoContent();
        $this->assertModelMissing($template);
        $this->assertModelExists($rule);
        $this->assertDatabaseMissing('alert_template_map', ['alert_templates_id' => $template->id]);
    }

    public function testTheDefaultTemplateCannotBeDeleted(): void
    {
        $default = AlertTemplate::firstOrCreate(['name' => 'Default Alert Template'], ['template' => 'x']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->delete(self::URI . '/' . $default->id)->assertStatus(409)
            ->assertJsonPath('errors.0.detail', 'The default template cannot be deleted.');

        $this->assertModelExists($default);
    }

    public function testListQueriesDoNotGrowWithTemplates(): void
    {
        $ids = AlertTemplate::factory()->count(5)->create()->pluck('id')->implode(',');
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
        $template = AlertTemplate::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $data = $this->getJson(self::URI . '/' . $template->id)->assertOk()->json('data');

        $this->assertSame(['id', 'type', 'attributes', 'relationships', 'links'], array_keys($data));
        $this->assertSame(['name', 'template', 'title', 'recoveryTitle'], array_keys($data['attributes']));
        $this->assertSame(['alertRules'], array_keys($data['relationships']));
    }

    public function testCreate(): void
    {
        $rule = AlertRule::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['alert-template.create']));

        $response = $this->send('POST', self::URI, [
            'type' => 'alert-templates',
            'attributes' => ['name' => 'Short', 'template' => '{{ $alert->title }}', 'recoveryTitle' => 'Recovered'],
            'relationships' => ['alertRules' => ['data' => [['type' => 'alert-rules', 'id' => (string) $rule->id]]]],
        ])->assertCreated();

        $template = AlertTemplate::where('name', 'Short')->firstOrFail();
        $response->assertHeader('Location', route('api.v1.alert-templates.show', $template->id))
            ->assertJsonPath('links.self', route('api.v1.alert-templates.show', $template->id))
            ->assertJsonPath('data.id', (string) $template->id)
            ->assertJsonPath('data.type', 'alert-templates')
            ->assertJsonPath('data.attributes.template', '{{ $alert->title }}')
            ->assertJsonPath('data.attributes.title', null)
            ->assertJsonPath('data.attributes.recoveryTitle', 'Recovered');
        $this->assertSame([$rule->id], $template->alertRules()->pluck('alert_rules.id')->all());
    }

    public function testCreateValidation(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $pointers = fn (array $data): array => array_column(array_column($this->send('POST', self::URI, $data)->assertStatus(422)->json('errors'), 'source'), 'pointer');

        $this->assertEqualsCanonicalizing(['/data/attributes/name', '/data/attributes/template'], $pointers(['type' => 'alert-templates', 'attributes' => []]));
        $this->assertSame(['/data/attributes/template'], $pointers(['type' => 'alert-templates', 'attributes' => ['name' => 'Broken', 'template' => '@if(']]));
        $this->assertSame(['/data/attributes/name'], $pointers(['type' => 'alert-templates', 'attributes' => ['name' => 'Default Alert Template', 'template' => 'x']]));
        $this->assertSame(['/data/attributes/name'], $pointers(['type' => 'alert-templates', 'attributes' => ['name' => '<b>Bold</b>', 'template' => 'x']]));
        $this->assertSame(['/data/attributes'], $pointers(['type' => 'alert-templates', 'attributes' => ['name' => 'Extra', 'template' => 'x', 'title_rec' => 'x']]));
        $this->assertSame(['/data/id'], $pointers(['type' => 'alert-templates', 'id' => '5', 'attributes' => ['name' => 'Own id', 'template' => 'x']]));
        $this->assertSame(['/data/relationships'], $pointers(['type' => 'alert-templates', 'attributes' => ['name' => 'Rel', 'template' => 'x'], 'relationships' => ['devices' => ['data' => []]]]));
        $this->assertSame(['/data/relationships/alertRules/data/0'], $pointers(['type' => 'alert-templates', 'attributes' => ['name' => 'Rel', 'template' => 'x'], 'relationships' => ['alertRules' => ['data' => [['type' => 'devices', 'id' => '1']]]]]));
        $this->json('POST', self::URI, [], ['Content-Type' => 'application/vnd.api+json'])->assertStatus(422)->assertJsonPath('errors.0.source.pointer', '/data');

        $this->send('POST', self::URI, ['type' => 'alert-rules', 'attributes' => ['name' => 'Wrong type', 'template' => 'x']])
            ->assertStatus(409)->assertJsonPath('errors.0.status', '409');
        $this->send('POST', self::URI, ['type' => 'alert-templates', 'attributes' => ['name' => 'Missing rule', 'template' => 'x'], 'relationships' => ['alertRules' => ['data' => [['type' => 'alert-rules', 'id' => '99999999']]]]])
            ->assertNotFound()->assertJsonPath('errors.0.source.pointer', '/data/relationships/alertRules/data');
        $this->postJson(self::URI, ['data' => ['type' => 'alert-templates', 'attributes' => ['name' => 'Plain JSON', 'template' => 'x']]])->assertStatus(415);

        $this->assertSame(0, AlertTemplate::whereIn('name', ['Broken', 'Extra', 'Own id', 'Rel', 'Wrong type', 'Missing rule', 'Plain JSON'])->count());
    }

    public function testUpdateOnlyChangesWhatIsSent(): void
    {
        $template = AlertTemplate::factory()->create(['name' => 'Before', 'template' => 'body', 'title' => 'Title', 'title_rec' => 'Recovery']);
        $rule = AlertRule::factory()->create();
        $template->alertRules()->attach($rule->id);
        Sanctum::actingAs($this->userWithPermissions(['alert-template.update']));
        $uri = self::URI . '/' . $template->id;

        $this->send('PATCH', $uri, ['type' => 'alert-templates', 'id' => (string) $template->id, 'attributes' => ['title' => null]])
            ->assertOk()
            ->assertJsonPath('links.self', url($uri))
            ->assertJsonPath('data.attributes.name', 'Before')
            ->assertJsonPath('data.attributes.template', 'body')
            ->assertJsonPath('data.attributes.title', null)
            ->assertJsonPath('data.attributes.recoveryTitle', 'Recovery');
        $this->assertSame([$rule->id], $template->alertRules()->pluck('alert_rules.id')->all());

        $this->send('PATCH', $uri, ['type' => 'alert-templates', 'id' => (string) ($template->id + 1), 'attributes' => ['title' => 'x']])->assertStatus(409);
        $this->send('PATCH', $uri, ['type' => 'alert-templates', 'attributes' => ['title' => 'x']])->assertStatus(422);
        $this->send('PATCH', $uri, ['type' => 'alert-templates', 'id' => (string) $template->id, 'attributes' => ['name' => '']])->assertStatus(422);
        $this->send('PATCH', self::URI . '/99999999', ['type' => 'alert-templates', 'id' => '99999999'])->assertNotFound();
    }

    public function testUpdateReplacesRulesAndARuleOnlyHasOneTemplate(): void
    {
        $template = AlertTemplate::factory()->create();
        $other = AlertTemplate::factory()->create();
        [$old, $taken] = AlertRule::factory()->count(2)->create()->all();
        $template->alertRules()->attach($old->id);
        $other->alertRules()->attach($taken->id);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->send('PATCH', self::URI . '/' . $template->id, [
            'type' => 'alert-templates',
            'id' => (string) $template->id,
            'relationships' => ['alertRules' => ['data' => [['type' => 'alert-rules', 'id' => (string) $taken->id]]]],
        ])->assertOk();

        $this->assertSame([$taken->id], $template->alertRules()->pluck('alert_rules.id')->all());
        $this->assertSame([], $other->alertRules()->pluck('alert_rules.id')->all());
    }

    public function testTheDefaultTemplateKeepsItsName(): void
    {
        $default = AlertTemplate::firstOrCreate(['name' => 'Default Alert Template'], ['template' => 'x']);
        Sanctum::actingAs(User::factory()->admin()->create());
        $uri = self::URI . '/' . $default->id;

        $this->send('PATCH', $uri, ['type' => 'alert-templates', 'id' => (string) $default->id, 'attributes' => ['name' => 'Renamed']])
            ->assertStatus(422)->assertJsonPath('errors.0.source.pointer', '/data/attributes/name');
        $this->send('PATCH', $uri, ['type' => 'alert-templates', 'id' => (string) $default->id, 'attributes' => ['name' => 'Default Alert Template', 'title' => 'New']])
            ->assertOk()->assertJsonPath('data.attributes.title', 'New');
    }

    public function testWritesNeedTheirPermission(): void
    {
        $template = AlertTemplate::factory()->create(['name' => 'Kept']);
        $create = ['type' => 'alert-templates', 'attributes' => ['name' => 'Denied', 'template' => 'x']];
        $update = ['type' => 'alert-templates', 'id' => (string) $template->id, 'attributes' => ['name' => 'Changed']];

        $updater = $this->userWithPermissions(['alert-template.view', 'alert-template.update']);
        $creator = $this->userWithPermissions(['alert-template.view', 'alert-template.create']);

        Sanctum::actingAs($updater);
        $this->send('POST', self::URI, $create)->assertForbidden();

        Sanctum::actingAs($creator);
        $this->send('PATCH', self::URI . '/' . $template->id, $update)->assertForbidden();

        $this->assertSame('Kept', $template->refresh()->name);
        $this->assertFalse(AlertTemplate::where('name', 'Denied')->exists());
    }
}
