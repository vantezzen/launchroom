<?php

declare(strict_types=1);

namespace App\Data\Domains;

use App\Enums\Domains\BotCheckMode;
use Spatie\LaravelData\Data;

/**
 * A domain's bot protection at the edge (D158, docs/22): `on` shows
 * browser-looking visitors that haven't passed yet a short check page
 * before the app, `log` only counts who would have seen it. Requests under
 * an `except` prefix never see it. Off is no bot protection (null on the
 * domain). Checked by grammar in App\Actions\Domains\UpdateDomainRouting
 * and again by launchroomd.
 */
final class DomainBotCheckData extends Data
{
    /**
     * @param  list<string>  $except
     */
    public function __construct(
        public BotCheckMode $mode,
        public array $except = [],
    ) {}

    /**
     * The protocol shape (`RouteSpec.botCheck`).
     *
     * @return array{mode: string, except?: list<string>}
     */
    public function toRoute(): array
    {
        return [
            'mode' => $this->mode->value,
            ...($this->except === [] ? [] : ['except' => $this->except]),
        ];
    }
}
