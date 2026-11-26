<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;

class JobCategory extends Model
{
    use SoftDeletes;

    protected static function booted(): void
    {
        // Keep the API's cached question totals fresh.
        static::saved(fn () => Cache::forget('content:question-counts:v1'));
        static::deleted(fn () => Cache::forget('content:question-counts:v1'));
    }

    protected $fillable = [
        'admin_id',
        'category_id',
        'uuid',
        'name',
        'slug',
        'name_in_bangla',
        'content',
        'site_title',
        'meta_title',
        'meta_keywords',
        'meta_description',
        'meta_article_tags',
        'status',
        'sort_order'
    ];

    public function exams()
    {
        return $this->hasMany(Exam::class, 'job_category_id');
    }

    public function questions()
    {
        return $this->hasMany(Question::class, 'job_category_id');
    }

    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }
}
