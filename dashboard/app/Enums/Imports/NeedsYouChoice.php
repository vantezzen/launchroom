<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * One answer to a Needs-you question ({@see NeedsYouType::choices()}).
 */
enum NeedsYouChoice: string
{
    /** value_unknown: the pasted value (NeedsYouAnswer::$valueRef). */
    case ProvideValue = 'provide_value';
    case LeaveEmpty = 'leave_empty';
    /** choose_server: NeedsYouAnswer::$serverId. */
    case UseServer = 'use_server';
    case UseSuggestedName = 'use_suggested_name';
    /** name_taken: NeedsYouAnswer::$text. */
    case Rename = 'rename';
    /** domain_taken: leave the domain where it is. */
    case Leave = 'leave';
    /** domain_taken: move it to the imported service (owners and admins). */
    case MoveHere = 'move_here';
    /** reach_database: the user unlocked it at the source; the reach step tries again. */
    case CheckAgain = 'check_again';
    /** reach_database: a link to a dump file the user pasted (Heroku `pg:backups:url`), NeedsYouAnswer::$valueRef. */
    case BackupLink = 'backup_link';
    case Upload = 'upload';
    case StartEmpty = 'start_empty';
    /** registry_credentials: the team added the sign-in (D91). */
    case CredentialsAdded = 'credentials_added';
    /** Leave it on the old platform for now (it isn't imported). */
    case KeepAtSource = 'keep_at_source';
    case WithoutExtension = 'without_extension';
    /** cron_schedule: NeedsYouAnswer::$text. */
    case SetSchedule = 'set_schedule';
    /** pick_repository: NeedsYouAnswer::$repositoryId. */
    case PickRepository = 'pick_repository';
    /** persistent_redis, redis_data: copy its keys from the source (db_import from its redis:// URL). */
    case Copy = 'copy';
    /** bucket_keys: an access key id and its secret, sealed together (NeedsYouAnswer::$valueRef, JSON `{id, secret}`). */
    case ProvideKeys = 'provide_keys';
    /** volume_data: copy the old platform's volume on the same server (D142); NeedsYouAnswer::$text is its name, typed to confirm. */
    case CopyFromServer = 'copy_from_server';
    /** bucket_home: keep the files at the provider; the Bucket service uses them from there in production (D150). */
    case UseAtProvider = 'use_at_provider';
}
