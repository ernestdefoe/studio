<?php

/*
 * This file is part of ernestdefoe/studio.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ErnestDefoe\Studio\Content;

use ErnestDefoe\Studio\ActiveTheme;
use Flarum\Frontend\Document;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Filesystem\Factory as Filesystem;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Stamped on <html> by the server, so the first paint already has the right
 * fonts, with the two faces every page draws above the fold preloaded.
 */
final class Stamp
{
    public function __construct(
        private readonly ActiveTheme $theme,
        private readonly SettingsRepositoryInterface $settings,
        private readonly Filesystem $filesystem,
    ) {
    }

    public function __invoke(Document $document, ServerRequestInterface $request): void
    {
        // A visitor Wardrobe is serving another theme gets none of this.
        if (! $this->theme->for($request)) {
            return;
        }

        $fonts = (bool) $this->settings->get('ernestdefoe-studio.fonts', true);

        $document->extraAttributes['data-studio-fonts'] = fn () => $fonts ? 'on' : 'off';

        if ($fonts) {
            $assets = $this->filesystem->disk('flarum-assets');

            foreach (['schibsted-grotesk-latin-wght-normal', 'instrument-serif-latin-400-italic'] as $face) {
                $document->head[] = '<link rel="preload" href="'.e($assets->url('extensions/ernestdefoe-studio/fonts/'.$face.'.woff2')).'" as="font" type="font/woff2" crossorigin>';
            }
        }
    }
}
