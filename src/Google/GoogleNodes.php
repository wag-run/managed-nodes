<?php

namespace WagRun\ManagedNodes\Google;

use App\Engine\NodePackage;

/**
 * The Google Sheets trigger and actions, and the Google account they use,
 * which the core Send email node can also send through with Gmail.
 */
class GoogleNodes extends NodePackage
{
    public function name(): string
    {
        return 'wag-run/managed-nodes/google';
    }

    public function composerPackage(): string
    {
        return 'wag-run/managed-nodes';
    }

    public function label(): string
    {
        return 'Google';
    }

    public function description(): string
    {
        return __('managed-nodes::nodes.google_sheets.package_description');
    }

    public function nodes(): array
    {
        return [
            NewSheetRow::class,
            ReadSheetRows::class,
            AppendSheetRow::class,
            UpdateSheetRow::class,
        ];
    }

    public function credentialTypes(): array
    {
        return [new GoogleOAuth];
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../../lang', 'managed-nodes');

        parent::boot();
    }
}
