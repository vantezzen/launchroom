<?php

declare(strict_types=1);

namespace App\Data\Storage;

use Spatie\LaravelData\Data;

/** Data that ran on two servers after a takeover, until someone closes it (D170, contract-2 §3.8). */
final class TakeoverData extends Data
{
    public function __construct(
        public string $id,
        public string $title,
        public string $text,
        /** Still running there: closing it wouldn't help. */
        public bool $canClose,
    ) {}
}
