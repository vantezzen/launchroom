<?php

declare(strict_types=1);

namespace App\Support\Deployments\Failures;

use App\Enums\DeploymentFailureClass;

/**
 * Where the user docs explain each known failure (D118): a page under the
 * docs root with the heading's anchor, for the failure card's "Learn more".
 * Every catalogue entry has one (FailureDocsTest); a failure the catalogue
 * doesn't know gets its class's page.
 */
final class FailureDocs
{
    private const string BUILDS = 'troubleshooting/builds';

    private const string HEALTH = 'troubleshooting/health-checks';

    private const array PAGES = [
        // DeployFailures
        'missing_secret' => self::BUILDS.'#a-secret-the-app-needs-is-missing',
        'short_gap' => self::BUILDS.'#not-enough-memory-to-start-the-new-version',
        'not_enough_memory' => self::BUILDS.'#not-enough-memory-to-start-the-new-version',
        'no_runtime_server' => self::HEALTH.'#deploy-failed-no-server-can-run-this-service',
        'no_eligible_server' => self::HEALTH.'#deploy-failed-no-server-can-run-this-service',
        'volume_server_unavailable' => self::HEALTH.'#deploy-failed-no-server-can-run-this-service',
        'previous_not_stopped' => self::HEALTH.'#deploy-stuck-at-roll-out',
        // FailureCatalogue
        'cannot_plan' => self::BUILDS.'#build-failed-launchroom-couldnt-detect-how-to-build-this-app',
        'toolchain_version' => self::BUILDS.'#build-failed-launchroom-couldnt-look-up-the-language-version',
        'app_in_subfolder' => self::BUILDS.'#build-failed-your-app-is-in-a-subfolder',
        'python_server_missing' => self::HEALTH.'#start-failed-gunicorn-or-uvicorn-isnt-installed',
        'buildkit_userns' => self::BUILDS.'#this-server-blocks-what-builds-need',
        'buildkit_oom' => self::BUILDS.'#build-failed-the-build-ran-out-of-memory',
        'buildkit_unavailable' => self::BUILDS.'#buildkit-didnt-start',
        'no_start_command' => self::BUILDS.'#nothing-says-how-to-start-this-app',
        'port_mismatch' => self::HEALTH.'#health-check-failed-your-app-listens-on-another-port',
        'port_loopback' => self::HEALTH.'#health-check-failed-your-app-only-accepts-connections-from-itself',
        'no_port' => self::HEALTH.'#health-check-failed-your-app-is-not-listening-on-any-port',
        'out_of_memory_build' => self::BUILDS.'#build-failed-the-build-ran-out-of-memory',
        'pnpm_lockfile' => self::BUILDS.'#build-failed-the-lockfile-is-out-of-date',
        'npm_lockfile' => self::BUILDS.'#build-failed-the-lockfile-is-out-of-date',
        'yarn_lockfile' => self::BUILDS.'#build-failed-the-lockfile-is-out-of-date',
        'php_extension' => self::BUILDS.'#a-native-module-or-php-extension-is-missing',
        'native_module' => self::BUILDS.'#a-native-module-or-php-extension-is-missing',
        'missing_variable' => self::BUILDS.'#a-variable-is-missing',
        'health_refused' => self::HEALTH.'#health-check-failed-nothing-answered-on-the-port',
        'health_timeout' => self::HEALTH.'#health-check-failed-your-app-took-too-long-to-become-healthy',
        // BuildFailures
        'build_disk_full' => self::BUILDS.'#the-server-ran-out-of-disk-during-the-build',
        'build_dns' => self::BUILDS.'#the-build-couldnt-look-up-a-host-name',
        'build_database' => self::BUILDS.'#the-build-tried-to-reach-your-database',
        'build_idle' => self::BUILDS.'#the-build-printed-nothing-for-20-minutes',
        'build_module_not_found' => self::BUILDS.'#a-module-isnt-found-during-the-build',
        'build_rate_limited' => self::BUILDS.'#registry-or-network-trouble',
        'django_settings_build' => self::BUILDS.'#a-variable-is-missing',
        // RuntimeFailures
        'command_not_found' => self::HEALTH.'#the-image-or-start-command-is-wrong',
        'not_executable' => self::HEALTH.'#the-image-or-start-command-is-wrong',
        'wrong_platform' => self::BUILDS.'#no-online-build-server-can-build-for-linuxarm64',
        'mount_failed' => self::HEALTH.'#the-image-or-start-command-is-wrong',
        'storage_missing' => self::HEALTH.'#the-service-is-waiting-for-its-disk',
        'storage_mismatch' => self::HEALTH.'#the-service-is-waiting-for-its-disk',
        'storage_claimed' => self::HEALTH.'#another-server-still-uses-the-data',
        'invalid_user' => self::HEALTH.'#the-image-or-start-command-is-wrong',
        'image_not_found' => self::HEALTH.'#the-image-or-start-command-is-wrong',
        'image_unauthorized' => self::HEALTH.'#the-image-or-start-command-is-wrong',
        'image_rate_limited' => self::BUILDS.'#registry-or-network-trouble',
        'image_network' => self::BUILDS.'#registry-or-network-trouble',
        'no_space' => self::BUILDS.'#the-server-ran-out-of-disk-during-the-build',
        'host_not_allowed' => self::HEALTH.'#your-app-refuses-its-own-domain',
        'out_of_memory' => self::HEALTH.'#start-failed-the-app-exited',
        'jvm_out_of_memory' => self::HEALTH.'#start-failed-the-app-exited',
        'killed' => self::HEALTH.'#start-failed-the-app-exited',
        'crashed_signal' => self::HEALTH.'#start-failed-the-app-exited',
        'rails_master_key' => self::BUILDS.'#a-secret-the-app-needs-is-missing',
        'rails_server_running' => self::HEALTH.'#start-failed-the-app-exited',
        'django_disallowed_host' => self::HEALTH.'#your-app-refuses-its-own-domain',
        'rails_blocked_host' => self::HEALTH.'#your-app-refuses-its-own-domain',
        'csrf_origin' => self::HEALTH.'#your-app-refuses-its-own-domain',
        'phoenix_check_origin' => self::HEALTH.'#your-app-refuses-its-own-domain',
        'user_switch' => self::HEALTH.'#start-failed-the-app-exited',
        'volume_permission' => self::HEALTH.'#start-failed-the-app-exited',
        'port_in_use' => self::HEALTH.'#start-failed-the-app-exited',
        'database_unreachable' => self::HEALTH.'#start-failed-the-app-exited',
        'module_not_found' => self::HEALTH.'#start-failed-the-app-exited',
        'gunicorn_timeout' => self::HEALTH.'#start-failed-the-app-exited',
        'disk_full_runtime' => self::BUILDS.'#the-server-ran-out-of-disk-during-the-build',
        'health_status' => self::HEALTH.'#health-check-failed-your-app-answers-with-an-error-status',
        'health_auth' => self::HEALTH.'#health-check-failed-your-app-asks-the-check-to-sign-in',
        'health_not_http' => self::HEALTH.'#health-check-failed-your-app-doesnt-answer-http-on-its-port',
    ];

    /**
     * The page for a catalogue key, null for a key without one.
     */
    public static function forKey(string $key): ?string
    {
        return self::PAGES[$key] ?? null;
    }

    /**
     * The page for a failure the catalogue doesn't know, by its class.
     */
    public static function forClass(DeploymentFailureClass $class): string
    {
        return match ($class) {
            DeploymentFailureClass::PlanError, DeploymentFailureClass::BuildError, DeploymentFailureClass::BuildTimeout, DeploymentFailureClass::Transient => self::BUILDS.'#reading-a-failed-build',
            DeploymentFailureClass::HealthTimeout, DeploymentFailureClass::PortMismatch, DeploymentFailureClass::RuntimeError => self::HEALTH.'#what-the-deployment-log-shows',
            DeploymentFailureClass::ReleaseError => self::HEALTH.'#release-command-failed',
            DeploymentFailureClass::PlacementError => self::HEALTH.'#deploy-failed-no-server-can-run-this-service',
            default => 'projects/debug-a-failed-deploy',
        };
    }

    /**
     * Every page with its anchor (the docs check: each must exist).
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        return self::PAGES;
    }
}
