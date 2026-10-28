<?php

namespace Database\Factories;

use App\Models\Deployment;
use App\Models\DeploymentWebhookDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeploymentWebhookDelivery>
 */
class DeploymentWebhookDeliveryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'deployment_id' => Deployment::factory(),
            'project_id' => fn (array $attributes): string => Deployment::query()->whereKey($attributes['deployment_id'])->firstOrFail()->project_id,
            'event' => 'deployment.ready',
            'status' => DeploymentWebhookDelivery::STATUS_PENDING,
            'attempts' => 0,
            'response_status' => null,
            'last_error' => null,
            'last_attempt_at' => null,
            'delivered_at' => null,
        ];
    }

    public function delivered(): static
    {
        return $this->state(fn (): array => [
            'status' => DeploymentWebhookDelivery::STATUS_DELIVERED,
            'attempts' => 1,
            'response_status' => 200,
            'last_attempt_at' => now(),
            'delivered_at' => now(),
        ]);
    }

    public function failed(string $reason = 'Webhook tidak dapat dikirim.'): static
    {
        return $this->state(fn (): array => [
            'status' => DeploymentWebhookDelivery::STATUS_FAILED,
            'attempts' => 3,
            'response_status' => 503,
            'last_error' => $reason,
            'last_attempt_at' => now(),
        ]);
    }
}
