<?php

declare(strict_types=1);

use App\Support\Traces\RequestPath;
use Tests\Support\Traces;

/*
| The dashboard's copy of the edge's path normalisation (docs/23 §2.1)
| against the shared vectors that launchroomd and the Caddy module run too.
*/

test('request paths normalise like the edge records them', function (): void {
    $vectors = Traces::json(Traces::dir().'/paths.json')['vectors'];
    expect($vectors)->toBeArray()->not->toBeEmpty();

    foreach ($vectors as $vector) {
        expect(RequestPath::normalise($vector['in']))->toBe($vector['want'], 'in: '.$vector['in']);
    }
});
