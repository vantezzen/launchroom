<?php

declare(strict_types=1);

namespace App\Http\Controllers\SitePreviews;

use App\Http\Controllers\Controller;
use App\Http\Routing\RouteScope;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\SitePreview;
use App\Services\SitePreviews\SitePreviewStore;
use App\Support\Images\IconImage;
use App\Support\Images\PreviewImage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams a deployment's site preview picture or icon (D166, docs/09 R63)
 * to whoever may view the deployment: a fixed content type, nosniff and a
 * CSP that forbids everything, private caching (immutable with the
 * content hash as `?v=`). Never public.
 */
final class SitePreviewController extends Controller
{
    public function __invoke(Request $request, Project $project, Environment $environment, Deployment $deployment, string $kind, SitePreviewStore $store): Response
    {
        RouteScope::deployment($project, $environment, $deployment);
        Gate::authorize('view', $deployment);

        $preview = $deployment->sitePreview;
        abort_unless($preview instanceof SitePreview, 404);
        Gate::authorize('view', $preview);

        [$type, $version, $types] = $kind === 'image'
            ? [$preview->image_type, $preview->image_version, PreviewImage::CONTENT_TYPES]
            : [$preview->icon_type, $preview->icon_version, IconImage::CONTENT_TYPES];

        $contentType = $type === null ? null : ($types[$type] ?? null);
        abort_if($contentType === null, 404);
        $bytes = $store->read($preview, $deployment, $kind === 'image' ? 'image' : 'icon');
        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => $contentType,
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => 'inline; filename="preview.'.$type.'"',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Cache-Control' => $request->query('v') === $version ? 'private, max-age=31536000, immutable' : 'private, no-cache',
        ]);
    }
}
