<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Templates\TeamTemplateSource;
use App\Models\Team;
use App\Models\Templates\TeamTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TeamTemplate>
 */
class TeamTemplateFactory extends Factory
{
    public const string WHOAMI = <<<'YAML'
        schema: launchroom.template/v1
        id: whoami
        name: Whoami
        tagline: Answers every request with what it saw.
        description: A tiny web server that prints the request it received. Handy to check domains and headers.
        category: developer
        logo: docker
        services:
          whoami:
            image: docker.io/traefik/whoami:v1.11.0
            command: ["--port", "8080"]
            ports: ["8080"]
            x-launchroom: {name: Whoami, logo: docker}
        YAML;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'slug' => 'whoami',
            'name' => 'Whoami',
            'source' => TeamTemplateSource::Paste,
            'source_url' => null,
            'content' => self::WHOAMI,
            'content_sha256' => hash('sha256', self::WHOAMI),
        ];
    }

    public function fromUrl(string $url = 'https://raw.githubusercontent.com/example/templates/main/whoami.yaml'): static
    {
        return $this->state(['source' => TeamTemplateSource::Url, 'source_url' => $url, 'fetched_at' => now()]);
    }
}
