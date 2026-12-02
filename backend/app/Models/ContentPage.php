<?php

declare(strict_types=1);

namespace App\Models;

use App\Http\Controllers\SeoController;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['slug', 'title', 'content_html', 'seo_title', 'seo_description', 'is_published', 'show_in_footer', 'footer_group', 'sort_order'])]
class ContentPage extends Model
{
    protected static function booted(): void
    {
        static::saved(function (): void {
            SeoController::clearCaches();
        });

        static::deleted(function (): void {
            SeoController::clearCaches();
        });
    }

    protected function casts(): array
    {
        return [
            'is_published' => 'boolean',
            'show_in_footer' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
