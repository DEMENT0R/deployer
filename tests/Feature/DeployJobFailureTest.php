<?php

namespace Tests\Feature;

use App\Enums\DeployAction;
use App\Enums\DeployStatus;
use App\Jobs\DeployInstanceJob;
use App\Models\Deployment;
use App\Models\Instance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class DeployJobFailureTest extends TestCase
{
    use RefreshDatabase;

    public function test_dead_worker_marks_running_deployment_failed(): void
    {
        config([
            'deployer.notify_in_panel' => false,
            'deployer.notify_on_finish' => false,
        ]);

        $user = User::factory()->create();
        $instance = Instance::factory()->create();

        $deployment = Deployment::create([
            'instance_id' => $instance->id,
            'user_id' => $user->id,
            'branch' => 'main',
            'action' => DeployAction::Full->value,
            'status' => DeployStatus::Running,
        ]);

        (new DeployInstanceJob($deployment->id))->failed(new RuntimeException('queue timeout'));

        $deployment->refresh();

        $this->assertSame(DeployStatus::Failed, $deployment->status);
        $this->assertNotNull($deployment->finished_at);
        $this->assertStringContainsString('Deploy job did not finish', (string) $deployment->output);
    }

    public function test_finished_deployment_is_not_touched(): void
    {
        config([
            'deployer.notify_in_panel' => false,
            'deployer.notify_on_finish' => false,
        ]);

        $user = User::factory()->create();
        $instance = Instance::factory()->create();

        $deployment = Deployment::create([
            'instance_id' => $instance->id,
            'user_id' => $user->id,
            'branch' => 'main',
            'action' => DeployAction::Full->value,
            'status' => DeployStatus::Success,
        ]);

        (new DeployInstanceJob($deployment->id))->failed(new RuntimeException('late failure callback'));

        $deployment->refresh();

        $this->assertSame(DeployStatus::Success, $deployment->status);
        $this->assertNull($deployment->output);
    }
}
