<?php

namespace App\Models;

use App\Enums\Position;
use App\Enums\SectionStatus;
use Database\Factories\SectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property string $title
 * @property Position $position
 * @property string|null $description
 * @property string|null $icon
 * @property int $order
 * @property SectionStatus $status
 * @property bool $counts_toward_progress
 * @property string|null $pie_content_review
 * @property string|null $screen_to_shoulder
 * @property string|null $hands_on_shifts
 * @property-read Collection<int, Category> $categories
 * @property-read Quiz|null $quiz
 */
class Section extends Model
{
    /** @use HasFactory<SectionFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'title', 'position', 'description', 'icon', 'order', 'status', 'counts_toward_progress',
        'pie_content_review', 'screen_to_shoulder', 'hands_on_shifts',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => Position::class,
            'status' => SectionStatus::class,
            'counts_toward_progress' => 'boolean',
        ];
    }

    /**
     * @return HasMany<Category, $this>
     */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class)->orderBy('order');
    }

    /**
     * All checklist items in this section (across its categories), for counts.
     *
     * @return HasManyThrough<ChecklistItem, Category, $this>
     */
    public function checklistItems(): HasManyThrough
    {
        return $this->hasManyThrough(ChecklistItem::class, Category::class);
    }

    /**
     * The live version of this station's quiz, if it has one.
     *
     * @return HasOne<Quiz, $this>
     */
    public function quiz(): HasOne
    {
        return $this->hasOne(Quiz::class)->whereNull('retired_at');
    }

    /**
     * Every version of this station's quiz, including retired ones kept for
     * their links and results.
     *
     * @return HasMany<Quiz, $this>
     */
    public function quizVersions(): HasMany
    {
        return $this->hasMany(Quiz::class);
    }

    /**
     * @param  Builder<Section>  $query
     * @return Builder<Section>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('order');
    }

    /**
     * Limit the query to one position's training content.
     *
     * @param  Builder<Section>  $query
     * @return Builder<Section>
     */
    public function scopeForPosition(Builder $query, Position $position): Builder
    {
        return $query->where('sections.position', $position->value);
    }

    /**
     * Stations visible to trainees/managers and counted in reports.
     *
     * @param  Builder<Section>  $query
     * @return Builder<Section>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', SectionStatus::Published);
    }

    /**
     * Stations that count toward a trainee's completion, score and the
     * reports. An optional station (e.g. Games) can still be worked through
     * but is left out of all of them.
     *
     * @param  Builder<Section>  $query
     * @return Builder<Section>
     */
    public function scopeCounted(Builder $query): Builder
    {
        return $query->where('counts_toward_progress', true);
    }

    /**
     * Stations still being authored — excluded from trainee-facing views.
     *
     * @param  Builder<Section>  $query
     * @return Builder<Section>
     */
    public function scopeDraft(Builder $query): Builder
    {
        return $query->where('status', SectionStatus::Draft);
    }

    public function isPublished(): bool
    {
        return $this->status === SectionStatus::Published;
    }
}
