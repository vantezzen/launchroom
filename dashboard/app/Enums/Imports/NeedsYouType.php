<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * The decisions an import can't make itself (docs/25 §6.2), each with one
 * inline answer. `split_central_database` of the proposal is gone: a
 * central database is always one project (D134).
 */
enum NeedsYouType: string
{
    /** The source doesn't hand out a variable's value (sealed, locked, secret). */
    case ValueUnknown = 'value_unknown';
    /** No server has room for the project and its data. */
    case ChooseServer = 'choose_server';
    /** A project of that name exists; the next free name is used unless changed. */
    case NameTaken = 'name_taken';
    /** Another launchroom service uses the domain. */
    case DomainTaken = 'domain_taken';
    /** The database isn't reachable from outside the source yet. */
    case ReachDatabase = 'reach_database';
    /** The image is on a private registry the team has no sign-in for (D91). */
    case RegistryCredentials = 'registry_credentials';
    /** No platform hands out volume contents: upload an archive or start empty. */
    case VolumeData = 'volume_data';
    /** A Redis-like database that keeps its data (append-only file, a queue). */
    case PersistentRedis = 'persistent_redis';
    /** A Redis-like database used as a cache that launchroom can reach: it starts empty unless its keys are copied. */
    case RedisData = 'redis_data';
    /** A Postgres extension launchroom has no image for (TimescaleDB, …). */
    case UnsupportedExtension = 'unsupported_extension';
    /** A scheduled job without a schedule launchroom can read. */
    case CronSchedule = 'cron_schedule';
    /** The app's repository isn't reachable through the team's git connections. */
    case PickRepository = 'pick_repository';
    /** A bucket whose keys the source doesn't hand out (D144): paste them, or keep the files there. */
    case BucketKeys = 'bucket_keys';
    /** Where an S3 bucket's files live (D150): copied to the server (default), or used from the provider in production. */
    case BucketHome = 'bucket_home';

    /**
     * The answers it offers.
     *
     * @return list<NeedsYouChoice>
     */
    public function choices(): array
    {
        return match ($this) {
            self::ValueUnknown => [NeedsYouChoice::ProvideValue, NeedsYouChoice::LeaveEmpty],
            self::ChooseServer => [NeedsYouChoice::UseServer],
            self::NameTaken => [NeedsYouChoice::UseSuggestedName, NeedsYouChoice::Rename],
            self::DomainTaken => [NeedsYouChoice::Leave, NeedsYouChoice::MoveHere],
            self::ReachDatabase => [NeedsYouChoice::CheckAgain, NeedsYouChoice::BackupLink, NeedsYouChoice::Upload, NeedsYouChoice::StartEmpty],
            self::RegistryCredentials => [NeedsYouChoice::CredentialsAdded],
            self::VolumeData => [NeedsYouChoice::CopyFromServer, NeedsYouChoice::Upload, NeedsYouChoice::StartEmpty],
            self::PersistentRedis => [NeedsYouChoice::Copy, NeedsYouChoice::Upload, NeedsYouChoice::StartEmpty, NeedsYouChoice::KeepAtSource],
            self::RedisData => [NeedsYouChoice::StartEmpty, NeedsYouChoice::Copy],
            self::UnsupportedExtension => [NeedsYouChoice::WithoutExtension, NeedsYouChoice::KeepAtSource],
            self::CronSchedule => [NeedsYouChoice::SetSchedule, NeedsYouChoice::KeepAtSource],
            self::PickRepository => [NeedsYouChoice::PickRepository],
            self::BucketKeys => [NeedsYouChoice::ProvideKeys, NeedsYouChoice::KeepAtSource],
            self::BucketHome => [NeedsYouChoice::Copy, NeedsYouChoice::UseAtProvider],
        };
    }

    /** The answer the plan assumes until one is given; null: the question must be answered. */
    public function defaultChoice(): ?NeedsYouChoice
    {
        return match ($this) {
            self::NameTaken => NeedsYouChoice::UseSuggestedName,
            self::DomainTaken => NeedsYouChoice::Leave,
            self::RedisData => NeedsYouChoice::StartEmpty,
            self::BucketHome => NeedsYouChoice::Copy,
            default => null,
        };
    }

    /** What waits until it is answered. */
    public function wait(): NeedsYouWait
    {
        return match ($this) {
            self::ValueUnknown, self::RegistryCredentials, self::VolumeData => NeedsYouWait::Deploy,
            self::ReachDatabase, self::BucketKeys => NeedsYouWait::Copy,
            self::NameTaken, self::DomainTaken, self::RedisData, self::BucketHome => NeedsYouWait::Nothing,
            self::ChooseServer, self::PersistentRedis, self::UnsupportedExtension, self::CronSchedule, self::PickRepository => NeedsYouWait::Start,
        };
    }
}
