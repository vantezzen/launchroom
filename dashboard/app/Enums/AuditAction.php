<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Audited actions (docs/07 `audit_events`). Values are stable identifiers
 * stored in the hash chain: never rename a case value.
 */
enum AuditAction: string
{
    case SetupTokenCreated = 'instance.setup_token_created';
    case InstanceOwnerCreated = 'instance.owner_created';
    case InstanceTeamClaimed = 'instance.team_claimed';
    case OwnerTwoFactorReset = 'instance.owner_two_factor_reset';
    case TeamCreated = 'team.created';
    case MemberInvited = 'team.member_invited';
    case InvitationRevoked = 'team.invitation_revoked';
    case InvitationAccepted = 'team.invitation_accepted';
    case MemberRoleChanged = 'team.member_role_changed';
    case MemberRemoved = 'team.member_removed';
    case SigningKeyCreated = 'instance.signing_key_created';
    case ServerEnrollmentCreated = 'server.enrollment_created';
    case ServerEnrollmentCanceled = 'server.enrollment_canceled';
    case ServerEnrolled = 'server.enrolled';
    case ServerApproved = 'server.approved';
    case ServerRevoked = 'server.revoked';
    case VolumeDeletionConfirmed = 'server.volume_deletion_confirmed';
    case MeshEnabled = 'instance.mesh_enabled';
    case MeshOwnTailscaleConfigured = 'instance.mesh_own_tailscale_configured';
    case MeshNodeRemoved = 'server.mesh_node_removed';
    case MeshRejoinStarted = 'server.mesh_rejoin_started';
    case ProjectCreated = 'project.created';
    case ProjectImported = 'project.imported';
    case ProjectDeleted = 'project.deleted';
    case ProjectRenamed = 'project.renamed';
    case ProjectSecretsPolicyChanged = 'project.secrets_policy_changed';
    case ProjectIconChanged = 'project.icon_changed';
    case EnvironmentCreated = 'environment.created';
    case EnvironmentDeployed = 'environment.deployed';
    case ChangesDiscarded = 'environment.changes_discarded';
    case EnvironmentUpdated = 'environment.updated';
    case EnvironmentDeleted = 'environment.deleted';
    case EnvironmentReverted = 'environment.reverted';
    case ChangesPromoted = 'environment.changes_promoted';
    case AutoDeployResumed = 'environment.auto_deploy_resumed';
    case DeploymentPromoted = 'deployment.promoted';
    case ServiceCreated = 'service.created';
    case ServiceRemoved = 'service.removed';
    case ServiceRenamed = 'service.renamed';
    case VariableCreated = 'variable.created';
    case VariableUpdated = 'variable.updated';
    case VariableDeleted = 'variable.deleted';
    case VariablesImported = 'variable.imported';
    case SecretRevealed = 'variable.secret_revealed';
    case ConnectionCreated = 'connection.created';
    case ConnectionDeleted = 'connection.deleted';
    case DomainAdded = 'domain.added';
    case DomainRemoved = 'domain.removed';
    case DomainWwwRedirectChanged = 'domain.www_redirect_changed';
    case AppsDomainChanged = 'instance.apps_domain_changed';
    // Settings → Dashboard domain (docs/05 §4.1, D43).
    case DashboardDomainStarted = 'instance.dashboard_domain_started';
    case DashboardDomainCancelled = 'instance.dashboard_domain_cancelled';
    case DashboardDomainSwitched = 'instance.dashboard_domain_switched';
    case DashboardDomainReverted = 'instance.dashboard_domain_reverted';
    case DashboardDomainReset = 'instance.dashboard_domain_reset';
    case DeploymentRolledBack = 'deployment.rolled_back';
    case DeploymentRedeployed = 'deployment.redeployed';
    case DeploymentCancelled = 'deployment.cancelled';
    // Deploy now on a deployment waiting for its commit's checks (D111).
    case DeploymentChecksSkipped = 'deployment.checks_skipped';
    case VariablesRawEdited = 'variable.raw_edited';
    case GitHubAppCreated = 'github.app_created';
    case GitHubAppDisconnected = 'github.app_disconnected';
    case GitHubInstallationLinked = 'github.installation_linked';
    case GitConnectionCreated = 'git.connection_created';
    case GitConnectionAuthorized = 'git.connection_authorized';
    case GitConnectionDisconnected = 'git.connection_disconnected';
    case GitConnectionPrivateNetworkAllowed = 'git.connection_private_network_allowed';
    case GitHostKeysConfirmed = 'git.host_keys_confirmed';
    case GitWebhookSecretRevealed = 'git.webhook_secret_revealed';
    case BackupDestinationCreated = 'backup.destination_created';
    case BackupDestinationUpdated = 'backup.destination_updated';
    case BackupDestinationDeleted = 'backup.destination_deleted';
    case BackupDestinationPrivateNetworkAllowed = 'backup.destination_private_network_allowed';
    /** A destination's restic repository password was shown (disaster recovery with plain restic, docs/14 §3). */
    case BackupRepositoryPasswordRevealed = 'backup.repository_password_revealed';
    case BackupScheduleUpdated = 'backup.schedule_updated';
    case BackupStarted = 'backup.started';
    case RestoreStarted = 'backup.restore_started';
    // Data import and export (D55, docs/14 §12.5).
    case DataImportStarted = 'data.import_started';
    case DataImportFinished = 'data.import_finished';
    /** Cancelled before its task started (docs/14 §12.5). */
    case DataImportCancelled = 'data.import_cancelled';
    case DataImportSourceChecked = 'data.import_source_checked';
    /** A never-deployed database started alone for an import (docs/14 §12.9). */
    case DataImportPrepared = 'data.import_prepared';
    case DataExportStarted = 'data.export_started';
    case DataExportDownloaded = 'data.export_downloaded';
    // Copies between environments (D110, docs/14 §14.4).
    case DataCopyStarted = 'data.copy_started';
    case DataCopyFinished = 'data.copy_finished';
    case DataCopyCancelled = 'data.copy_cancelled';
    // Major database upgrades (D148, docs/14 §15).
    case DatabaseUpgradeStarted = 'database.upgrade_started';
    case DatabaseUpgradeFinished = 'database.upgrade_finished';
    case DatabaseUpgradeCancelled = 'database.upgrade_cancelled';
    case DatabaseUpgradeRolledBack = 'database.upgrade_rolled_back';
    case DatabaseUpgradeKept = 'database.upgrade_kept';
    // Cleaning up a database's tables (D169); meta maintenance (vacuum, vacuum_full) and table.
    case DatabaseMaintenanceStarted = 'database.maintenance_started';
    case DatabaseMaintenanceCancelled = 'database.maintenance_cancelled';
    // Password changes of a database (D180); meta outcome (changed, put_back, failed, attention), never a value.
    case DatabasePasswordChangeStarted = 'database.password_change_started';
    case DatabasePasswordChangeContinued = 'database.password_change_continued';
    case DatabasePasswordChangeFinished = 'database.password_change_finished';
    case RestoreSwapped = 'backup.restore_swapped';
    case BackupVolumeUpdated = 'backup.volume_updated';
    case FinalBackupSkipped = 'backup.final_backup_skipped';
    case PointInTimeRecoveryUpdated = 'backup.point_in_time_updated';
    case BackupVerificationStarted = 'backup.verification_started';
    case ServiceVolumeAdded = 'service.volume_added';
    case ServiceVolumeChanged = 'service.volume_changed';
    case ServiceVolumeRemoved = 'service.volume_removed';
    case ServiceVolumeAttached = 'service.volume_attached';
    case ServiceVolumeDetached = 'service.volume_detached';
    case ServiceImageChanged = 'service.image_changed';
    /** A Bucket service's bucket list changed (D144); meta from/to as `name (public)`. */
    case ServiceBucketsChanged = 'service.buckets_changed';
    /** Where a Bucket service's files live in an environment changed (D150); meta provider, endpoint, from/to, copy. Never keys. */
    case ServiceStorageMoved = 'service.storage_moved';
    /** The provider's keys or the previews choice of a Bucket service changed (D150); meta what, never keys. */
    case ServiceStorageChanged = 'service.storage_changed';
    // Extra disks and network shares (D170); meta names the server, and for a format the disk's model, size and serial.
    case StorageCreated = 'storage.created';
    case StorageFormatted = 'storage.formatted';
    case StorageAdopted = 'storage.adopted';
    case StorageRenamed = 'storage.renamed';
    case StorageTested = 'storage.tested';
    case StorageDetached = 'storage.detached';
    case StorageAttached = 'storage.attached';
    case StorageRemoved = 'storage.removed';
    case StorageSharedConfirmed = 'storage.shared_confirmed';
    case StorageTakeoverConfirmed = 'storage.takeover_confirmed';
    /** The old server still ran a database that was taken over; launchroom stopped it there. */
    case StorageTakenOverStopped = 'storage.taken_over_stopped';
    case StorageTakeoverClosed = 'storage.takeover_closed';
    /** Several servers may use one volume; whoever turned it on was warned. */
    case VolumeSharedAcrossServers = 'volume.shared_across_servers';
    case VolumeKeptOnOneServer = 'volume.kept_on_one_server';
    case StorageCopyDeleted = 'storage.copy_deleted';
    case StorageNetworkAdded = 'storage.network_added';
    case StorageAddressChanged = 'storage.address_changed';
    case StoragePublicConfirmed = 'storage.public_confirmed';
    case StorageServerDisconnected = 'storage.server_disconnected';
    // A service's data moving between a server's disks (D170); meta from, to, bytes and downtime.
    case ServiceDataMoveStarted = 'service.data_move_started';
    case ServiceDataMoveCancelled = 'service.data_move_cancelled';
    /** Someone agreed to a longer downtime than the dialog said; meta downtimeSeconds. */
    case ServiceDataMoveDowntimeAccepted = 'service.data_move_downtime_accepted';
    case ServiceDataMoveFinished = 'service.data_move_finished';
    case ServiceDataMoveFailed = 'service.data_move_failed';
    case ServiceDataMoveReverted = 'service.data_move_reverted';
    /** A Bucket service keeps a standby copy on another server (D160); meta environment, server. */
    case ServiceBucketCopyAdded = 'service.bucket_copy_added';
    /** A Bucket service's standby copy was removed (D160); meta environment, server. */
    case ServiceBucketCopyRemoved = 'service.bucket_copy_removed';
    /** Deletions the copy's guard held back were confirmed (D160); meta environment, count. */
    case ServiceBucketCopyDeletesApproved = 'service.bucket_copy_deletes_approved';
    /** A Bucket service switched to its copy while its server was offline (D160); meta environment, from, to, lastSyncedAt, objectsBehind. */
    case ServiceBucketCopyUsed = 'service.bucket_copy_used';
    /** An external service's values in an environment were saved (D159); meta environment, field names and the check's outcome, never values. */
    case ServiceExternalValuesSaved = 'service.external_values_saved';
    /** An external service's values were checked on demand (D159); meta environment and outcome. */
    case ServiceExternalChecked = 'service.external_checked';
    /** Which values an external service has in previews changed (D159); meta from/to. */
    case ServiceExternalPreviewsChanged = 'service.external_previews_changed';
    /** Variables found in apps became an external service (D162); meta preset, services, environments and variable names, never values. */
    case ServiceExternalFromVariables = 'service.external_from_variables';
    case ServiceStopped = 'service.stopped';
    case ServiceStarted = 'service.started';
    case ServiceRestarted = 'service.restarted';
    /** Hibernation mode or idle time changed (docs/24 §2.3); meta from/to, idle minutes. Also a preview's opt-out. */
    case ServiceHibernationChanged = 'service.hibernation_changed';
    /** Wake now (docs/24 §2.4). */
    case ServiceWoken = 'service.woken';
    /** Hibernate now. */
    case ServiceHibernated = 'service.hibernated';
    case ServerReplaced = 'server.replaced';
    case RecoveryFinished = 'instance.recovery_finished';
    case RecoveryDataChosen = 'recovery.data_chosen';
    case RecoveryPassphraseSet = 'backup.recovery_passphrase_set';
    case RecoveryKitDownloaded = 'backup.recovery_kit_downloaded';
    case RecoveryKitConfirmed = 'backup.recovery_kit_confirmed';
    case PreviewSettingsUpdated = 'preview.settings_updated';
    case PreviewStrategyChanged = 'preview.strategy_changed';
    case PreviewApproved = 'preview.approved';
    case PreviewDestroyed = 'preview.destroyed';
    case PreviewShareLinkCreated = 'preview.share_link_created';
    case PreviewShareLinkRevoked = 'preview.share_link_revoked';
    case PreviewBypassRotated = 'preview.bypass_rotated';
    case ControlPlaneUpdateStarted = 'instance.update_started';
    case ControlPlaneUpdateFinished = 'instance.update_finished';
    case FleetUpdateStarted = 'instance.fleet_update_started';
    case FleetUpdateFinished = 'instance.fleet_update_finished';
    case UpdatePreferencesChanged = 'instance.update_preferences_changed';
    case SitePreviewsChanged = 'instance.site_previews_changed';
    case DnsProviderChanged = 'instance.dns_provider_changed';
    case SharedEdgeChanged = 'server.shared_edge_changed';
    case DomainHstsChanged = 'domain.hsts_changed';
    case DomainRoutingChanged = 'domain.routing_changed';
    case EnvironmentProtectionChanged = 'environment.protection_changed';
    case RegistryStorageConfigured = 'instance.registry_storage_configured';
    case RegistryStoragePrivateNetworkAllowed = 'instance.registry_storage_private_network_allowed';
    case RegistryStorageRemoved = 'instance.registry_storage_removed';
    case RegistryConfigWritten = 'instance.registry_config_written';
    case ServerSettingsUpdated = 'server.settings_updated';
    case ServerRolesUpdated = 'server.roles_updated';
    case PublicEntryMoved = 'server.public_entry_moved';
    case ServerAppearanceUpdated = 'server.appearance_updated';
    case ReplicasRescheduled = 'server.replicas_rescheduled';
    case ServiceDegraded = 'service.degraded';
    // Interactive sessions (docs/03 §11, docs/09 R33).
    case ConsoleSessionStarted = 'session.console_started';
    case ConsoleSessionEnded = 'session.console_ended';
    case DataSessionStarted = 'session.data_started';
    case DataSessionEnded = 'session.data_ended';
    case RecoverySessionStarted = 'session.recovery_started';
    case RecoverySessionEnded = 'session.recovery_ended';
    case DatabaseStatementExecuted = 'database.statement_executed';
    case SessionRecordingViewed = 'session.recording_viewed';
    case ConsoleRecordingChanged = 'team.console_recording_changed';
    case MemberPermissionsChanged = 'team.member_permissions_changed';
    case ApiTokenCreated = 'api_token.created';
    case ApiTokenRevoked = 'api_token.revoked';
    case CliLoginApproved = 'api_token.cli_login_approved';
    case CliLoginDenied = 'api_token.cli_login_denied';
    // AI apps signing in to the MCP server (D165, docs/16 §7.7).
    case AppSignInApproved = 'api_token.app_sign_in_approved';
    case AppSignInDenied = 'api_token.app_sign_in_denied';
    // Robot tokens (D111, docs/16 §1.4).
    case RobotTokenCreated = 'robot_token.created';
    case RobotTokenRotated = 'robot_token.rotated';
    case RobotTokenRevoked = 'robot_token.revoked';
    // Deploy hooks (D124, docs/16 §1.5).
    case DeployHookCreated = 'deploy_hook.created';
    case DeployHookRevoked = 'deploy_hook.revoked';
    case DeployHookCalled = 'deploy_hook.called';
    case EnvExported = 'variable.env_exported';
    case DeploymentRequested = 'deployment.requested';
    // Alerts and notifications (docs/15 §3).
    case AlertChannelCreated = 'alerts.channel_created';
    case AlertChannelUpdated = 'alerts.channel_updated';
    case AlertChannelDeleted = 'alerts.channel_deleted';
    // Audit log forwarding (D50, docs/09 R34).
    case AuditSinkCreated = 'audit.sink_created';
    case AuditSinkUpdated = 'audit.sink_updated';
    case AuditSinkDeleted = 'audit.sink_deleted';
    case AlertRulesUpdated = 'alerts.rules_updated';
    // Config as code (docs/18).
    case ConfigFileApplied = 'config_file.applied';
    case ConfigFileInvalid = 'config_file.invalid';
    case ConfigFileExported = 'config_file.exported';
    case ConfigFileSettingsUpdated = 'config_file.settings_updated';
    // Settings → Email (D175).
    case EmailSettingsUpdated = 'instance.email_settings_updated';
    case EmailSettingsRemoved = 'instance.email_settings_removed';
    // Generate a Dockerfile (docs/20).
    case AiProviderUpdated = 'ai_provider.updated';
    case DockerfileGenerationTeamChanged = 'team.dockerfile_generation_changed';
    case DockerfileGenerationStarted = 'dockerfile_generation.started';
    case DockerfileGenerationUsed = 'dockerfile_generation.used';
    case DockerfileGenerationPullRequestOpened = 'dockerfile_generation.pull_request_opened';
    // Client certificates for servers (mTLS, D50, docs/03 §4.3).
    case ClientCertificatesChanged = 'instance.client_certificates_changed';
    case ClientCertificateIssued = 'server.client_certificate_issued';
    case ClientCertificatesRevoked = 'server.client_certificates_revoked';
    case ClientCertificateReissueAllowed = 'server.client_certificate_reissue_allowed';
    // Move to a new server (D56, docs/14 §13).
    case ServerMoveStarted = 'server.move_started';
    case ServerMoveItemFinished = 'server.move_item_finished';
    case ServerMoveItemRetried = 'server.move_item_retried';
    case ServerMoveItemStopped = 'server.move_item_stopped';
    case ServerMoveCancelled = 'server.move_cancelled';
    case ServerMoveCompleted = 'server.move_completed';
    case ControlPlaneMoveStarted = 'instance.control_plane_move_started';
    case ControlPlaneMoveClaimed = 'instance.control_plane_move_claimed';
    case ControlPlaneMoveApproved = 'instance.control_plane_move_approved';
    case ControlPlaneMoveCancelled = 'instance.control_plane_move_cancelled';
    case ControlPlaneHandoverStarted = 'instance.control_plane_handover_started';
    case ControlPlaneHandoverAborted = 'instance.control_plane_handover_aborted';
    case ControlPlaneHandedOver = 'instance.control_plane_handed_over';
    case ControlPlaneTakenOver = 'instance.control_plane_taken_over';
    case ControlPlaneMoveFinished = 'instance.control_plane_move_finished';
    // Temporary remote access (D61, docs/09 R39).
    case SshAccessStarted = 'access.ssh_started';
    case SshAccessEnded = 'access.ssh_ended';
    case DatabaseAccessStarted = 'access.database_started';
    case DatabaseAccessEnded = 'access.database_ended';
    case VolumeAccessStarted = 'access.volume_started';
    case VolumeAccessEnded = 'access.volume_ended';
    case AccessConnected = 'access.connected';
    case AccessAuthFailed = 'access.auth_failed';
    case AccessLocked = 'access.locked';
    // Security center (docs/22 §12).
    case WafModeChanged = 'waf.mode_changed';
    case WafParanoiaChanged = 'waf.paranoia_changed';
    case WafInspectBodyChanged = 'waf.inspect_body_changed';
    case WafExclusionAdded = 'waf.exclusion_added';
    case WafExclusionRemoved = 'waf.exclusion_removed';
    case SecurityFindingDismissed = 'security.finding_dismissed';
    case SecurityFindingReopened = 'security.finding_reopened';
    case SecurityInvestigationStarted = 'security.investigation_started';
    case SecuritySourcesChanged = 'instance.security_sources_changed';
    /** Settings → Build → Security updates (D140). */
    case SecurityUpdatesChanged = 'security.updates_changed';
    // Account settings (docs/09 R10).
    case AccountEmailChanged = 'account.email_changed';
    case AccountPasswordChanged = 'account.password_changed';
    /** A new address waits for confirmation; the old one stays until then. */
    case AccountEmailChangeRequested = 'account.email_change_requested';
    case AccountPasswordReset = 'account.password_reset';
    /** A reset proved an address nobody had proven; earlier sign-ins were removed. */
    case AccountAddressProven = 'account.address_proven';
    case AccountTwoFactorEnabled = 'account.two_factor_enabled';
    case AccountTwoFactorDisabled = 'account.two_factor_disabled';
    case AccountRecoveryCodesRegenerated = 'account.recovery_codes_regenerated';
    case AccountPasskeyAdded = 'account.passkey_added';
    case AccountPasskeyRemoved = 'account.passkey_removed';
    // `./launchroom reset-password` (OD20): a one-time sign-in link printed on the server.
    case SignInLinkIssued = 'account.sign_in_link_issued';
    // Private registries (D91): team sign-in details for upstream registries.
    case RegistryCredentialCreated = 'registry.credential_created';
    case RegistryCredentialUpdated = 'registry.credential_updated';
    case RegistryCredentialDeleted = 'registry.credential_deleted';

    // One-off commands (D105): the argv and outcome, never env values.
    case CommandStarted = 'command.started';
    case CommandFinished = 'command.finished';
    case CommandCancelled = 'command.cancelled';

    // App updates (D106): updates of image services to newer releases.
    case AppUpdateStarted = 'app_update.started';
    case AppUpdateCancelled = 'app_update.cancelled';
    case AutoUpdateChanged = 'app_update.auto_changed';

    // Project imports (D134): sources, runs and skipped items, never a token or value.
    case ImportSourceConnected = 'import.source_connected';
    case ImportSourceRemoved = 'import.source_removed';
    case ImportStarted = 'import.started';
    case ImportFinished = 'import.finished';
    case ImportCancelled = 'import.cancelled';
    case ImportItemSkipped = 'import.item_skipped';
    /** A copy of another platform's volume on the same server started (D142): server, volume name, target volume. */
    case ImportForeignVolumeCopied = 'import.foreign_volume_copied';

    // A team's own templates (D136): which file, where from and its hash, never the content.
    case TeamTemplateAdded = 'template.added';
    case TeamTemplateReplaced = 'template.replaced';
    case TeamTemplateUpdated = 'template.updated';
    case TeamTemplateRemoved = 'template.removed';
    case ServerIngressSwitched = 'server.ingress_switched';
    case ServerIngressSwitchedBack = 'server.ingress_switched_back';
    case ServerIngressSwitchBlocked = 'server.ingress_switch_blocked';

    // Set up DNS (D156): the provider and zone names, record names and types, never the token or other records' values.
    case DnsConnectionSaved = 'dns.connection_saved';
    case DnsConnectionRemoved = 'dns.connection_removed';
    case DomainDnsRecordsApplied = 'domain.dns_records_applied';
}
