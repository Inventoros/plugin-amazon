<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Starter\Tests\Feature;

use Inventoros\Plugins\Starter\Support\Permissions;
use Inventoros\Plugins\Starter\Support\Settings;
use Inventoros\Plugins\Starter\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

/**
 * The plugin's REST endpoint: /api/v1/plugins/{slug}/..., Sanctum tokens,
 * checked by core's api.permission middleware against both the user's role
 * and the token's abilities.
 */
final class ApiTest extends TestCase
{
    private const URI = '/api/v1/plugins/starter/settings';

    public function test_an_admin_reads_the_settings_of_their_organization(): void
    {
        Settings::for($this->organization->id)->put(['greeting' => 'From the API']);
        Sanctum::actingAs($this->admin);

        $this->getJson(self::URI)
            ->assertOk()
            ->assertExactJson(['data' => [
                'greeting' => 'From the API',
                'log_low_stock' => false,
            ]]);
    }

    public function test_guests_get_401_and_members_without_the_permission_403(): void
    {
        $this->getJson(self::URI)->assertUnauthorized();

        Sanctum::actingAs($this->member);
        $this->getJson(self::URI)->assertForbidden();
    }

    public function test_a_member_granted_the_permission_can_read(): void
    {
        $this->grantToMembers(Permissions::manage());
        Sanctum::actingAs($this->member->fresh());

        $this->getJson(self::URI)->assertOk();
    }

    public function test_a_token_without_the_ability_is_refused_even_for_an_admin(): void
    {
        $narrow = $this->admin->createToken('narrow', ['view_products'])->plainTextToken;

        $this->withToken($narrow)->getJson(self::URI)->assertForbidden();
    }

    public function test_a_token_scoped_to_the_plugin_permission_is_accepted(): void
    {
        $scoped = $this->admin->createToken('scoped', [Permissions::manage()])->plainTextToken;

        $this->withToken($scoped)->getJson(self::URI)->assertOk();
    }

    public function test_the_api_only_returns_the_callers_organization(): void
    {
        $other = $this->makeOrganization('Globex');
        Settings::for($other->id)->put(['greeting' => 'Not yours']);

        Sanctum::actingAs($this->admin);

        $this->getJson(self::URI)->assertOk()->assertJsonPath('data.greeting', Settings::DEFAULTS['greeting']);
    }
}
