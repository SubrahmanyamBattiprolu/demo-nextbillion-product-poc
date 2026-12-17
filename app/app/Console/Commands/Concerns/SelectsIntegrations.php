<?php

namespace App\Console\Commands\Concerns;

use App\Models\IntegrationConfig;
use Illuminate\Database\Eloquent\Collection;

/** For commands with an optional {integration?} slug argument. */
trait SelectsIntegrations
{
    /**
     * The named integration, or every active one. Prints an error when empty.
     *
     * @return Collection<int, IntegrationConfig>
     */
    private function selectedIntegrations(): Collection
    {
        $slug = $this->argument('integration');
        $configs = $slug
            ? IntegrationConfig::where('slug', $slug)->get()
            : IntegrationConfig::where('is_active', true)->orderBy('id')->get();

        if ($configs->isEmpty()) {
            $this->error($slug ? "Unknown integration: {$slug}" : 'No active integrations.');
        }

        return $configs;
    }
}
