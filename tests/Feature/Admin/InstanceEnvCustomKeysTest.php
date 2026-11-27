<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\Instance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InstanceEnvCustomKeysTest extends TestCase
{
    use RefreshDatabase;

    private ?string $base = null;

    protected function tearDown(): void
    {
        if ($this->base !== null && is_dir($this->base)) {
            @unlink($this->base.'/.env');
            @unlink($this->base.'/.env.backup');
            @rmdir($this->base);
        }

        parent::tearDown();
    }

    public function test_admin_adds_a_key_and_can_edit_its_value(): void
    {
        $instance = $this->instanceWithEnv("APP_ENV=testing\nFEATURE_FLAG=old\n");
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.instances.env.keys.store', $instance), ['key' => 'FEATURE_FLAG'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['FEATURE_FLAG'], $instance->fresh()->custom_env_keys);

        $variables = $this->variables($admin, $instance);

        $this->assertSame('old', $variables['FEATURE_FLAG']['value']);
        $this->assertTrue($variables['FEATURE_FLAG']['present']);

        $this->actingAs($admin)
            ->put(route('admin.instances.env.update', $instance), [
                'values' => ['FEATURE_FLAG' => 'new'],
            ])
            ->assertSessionHasNoErrors();

        $this->assertStringContainsString('FEATURE_FLAG=new', $this->env());
        $this->assertStringContainsString('APP_ENV=testing', $this->env());
    }

    public function test_a_custom_key_missing_from_the_file_is_shown_and_can_be_appended(): void
    {
        $instance = $this->instanceWithEnv("APP_ENV=testing\n");
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.instances.env.keys.store', $instance), ['key' => 'FEATURE_FLAG'])
            ->assertSessionHasNoErrors();

        $variables = $this->variables($admin, $instance);

        $this->assertFalse($variables['FEATURE_FLAG']['present']);
        $this->assertNull($variables['FEATURE_FLAG']['value']);

        $this->actingAs($admin)
            ->put(route('admin.instances.env.update', $instance), [
                'values' => ['FEATURE_FLAG' => 'on'],
            ])
            ->assertSessionHasNoErrors();

        $this->assertStringContainsString('FEATURE_FLAG=on', $this->env());
    }

    public function test_configured_reserved_invalid_and_duplicate_keys_are_rejected(): void
    {
        $instance = $this->instanceWithEnv("APP_ENV=testing\n");
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.instances.env.keys.store', $instance), ['key' => 'APP_URL'])
            ->assertSessionHasErrors('key');

        $this->actingAs($admin)
            ->post(route('admin.instances.env.keys.store', $instance), ['key' => 'SITE_TITLE_LABEL'])
            ->assertSessionHasErrors('key');

        foreach (['9BAD', 'BAD KEY', 'BAD=KEY', ''] as $invalid) {
            $this->actingAs($admin)
                ->post(route('admin.instances.env.keys.store', $instance), ['key' => $invalid])
                ->assertSessionHasErrors('key');
        }

        $this->actingAs($admin)
            ->post(route('admin.instances.env.keys.store', $instance), ['key' => 'FEATURE_FLAG'])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->post(route('admin.instances.env.keys.store', $instance), ['key' => 'FEATURE_FLAG'])
            ->assertSessionHasErrors('key');

        $this->assertSame(['FEATURE_FLAG'], $instance->fresh()->custom_env_keys);
    }

    public function test_stopping_management_keeps_the_line_in_the_file(): void
    {
        $instance = $this->instanceWithEnv("FEATURE_FLAG=on\nAPP_ENV=testing\n");
        $instance->update(['custom_env_keys' => ['FEATURE_FLAG']]);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->delete(route('admin.instances.env.keys.destroy', [$instance, 'FEATURE_FLAG']))
            ->assertSessionHasNoErrors();

        $this->assertSame("FEATURE_FLAG=on\nAPP_ENV=testing\n", $this->env());
        $this->assertEmpty($instance->fresh()->custom_env_keys);

        $response = $this->actingAs($admin)->get(route('admin.instances.env', $instance));

        $variables = collect($response->viewData('page')['props']['env']['variables'])->keyBy('key');
        // Ключ больше не управляемый, но лежит в файле — и потому всё равно отображается.
        $this->assertArrayHasKey('FEATURE_FLAG', $variables->all());
        $this->assertSame('on', $variables['FEATURE_FLAG']['value']);
        $response->assertInertia(fn ($page) => $page->where('env.hidden_count', 0));
    }

    public function test_deleting_from_env_removes_all_lines_and_keeps_the_rest_intact(): void
    {
        $original = "# keep\r\nFEATURE_FLAG=old\r\nFEATURE_FLAG=dup\r\nAPP_ENV=testing\r\n";
        $instance = $this->instanceWithEnv($original);
        $instance->update(['custom_env_keys' => ['FEATURE_FLAG']]);

        $this->actingAs($this->admin())
            ->delete(route('admin.instances.env.keys.destroy', [$instance, 'FEATURE_FLAG']), [
                'delete_from_env' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame("# keep\r\nAPP_ENV=testing\r\n", $this->env());
        $this->assertSame($original, file_get_contents($this->base.'/.env.backup'));
        $this->assertEmpty($instance->fresh()->custom_env_keys);
    }

    public function test_a_key_that_is_not_custom_cannot_be_removed(): void
    {
        $instance = $this->instanceWithEnv("FEATURE_FLAG=on\n");
        $instance->update(['custom_env_keys' => ['OTHER_KEY']]);

        $this->actingAs($this->admin())
            ->delete(route('admin.instances.env.keys.destroy', [$instance, 'FEATURE_FLAG']), [
                'delete_from_env' => true,
            ])
            ->assertSessionHasErrors('key');

        $this->assertSame("FEATURE_FLAG=on\n", $this->env());
        $this->assertSame(['OTHER_KEY'], $instance->fresh()->custom_env_keys);
    }

    public function test_deleting_from_a_missing_env_still_stops_management(): void
    {
        $instance = $this->instanceWithEnv(null);
        $instance->update(['custom_env_keys' => ['FEATURE_FLAG']]);

        $this->actingAs($this->admin())
            ->delete(route('admin.instances.env.keys.destroy', [$instance, 'FEATURE_FLAG']), [
                'delete_from_env' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertEmpty($instance->fresh()->custom_env_keys);
        $this->assertFileDoesNotExist($this->base.'/.env');
    }

    public function test_a_custom_secret_is_masked_before_reaching_the_browser(): void
    {
        $instance = $this->instanceWithEnv("MY_API_TOKEN=supersecretvalue\n");
        $instance->update(['custom_env_keys' => ['MY_API_TOKEN']]);

        $response = $this->actingAs($this->admin())->get(route('admin.instances.env', $instance));

        $variables = collect($response->viewData('page')['props']['env']['variables'])->keyBy('key');

        $this->assertTrue($variables['MY_API_TOKEN']['masked']);
        $response->assertDontSee('supersecretvalue');
    }

    public function test_tester_cannot_add_or_remove_custom_keys(): void
    {
        $instance = $this->instanceWithEnv("FEATURE_FLAG=on\n");
        $instance->update(['custom_env_keys' => ['FEATURE_FLAG']]);

        $tester = User::factory()->create(['role' => UserRole::Tester]);
        $instance->users()->attach($tester);

        $this->actingAs($tester)
            ->post(route('admin.instances.env.keys.store', $instance), ['key' => 'OTHER_KEY'])
            ->assertForbidden();

        $this->actingAs($tester)
            ->delete(route('admin.instances.env.keys.destroy', [$instance, 'FEATURE_FLAG']), [
                'delete_from_env' => true,
            ])
            ->assertForbidden();

        $this->assertSame(['FEATURE_FLAG'], $instance->fresh()->custom_env_keys);
        $this->assertSame("FEATURE_FLAG=on\n", $this->env());
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    /**
     * @return array<string, array{key: string, value: ?string, masked: bool, present: bool}>
     */
    private function variables(User $admin, Instance $instance): array
    {
        $response = $this->actingAs($admin)
            ->get(route('admin.instances.env', $instance))
            ->assertOk();

        return collect($response->viewData('page')['props']['env']['variables'])->keyBy('key')->all();
    }

    private function env(): string
    {
        return (string) file_get_contents($this->base.'/.env');
    }

    private function instanceWithEnv(?string $contents): Instance
    {
        $this->base = sys_get_temp_dir().'/deployer-env-'.uniqid();
        mkdir($this->base, 0755, true);

        if ($contents !== null) {
            file_put_contents($this->base.'/.env', $contents);
        }

        config(['deployer.allowed_path_prefixes' => [$this->base]]);

        return Instance::factory()->create([
            'path' => $this->base,
            'allowed_path_prefix' => $this->base,
        ]);
    }
}
