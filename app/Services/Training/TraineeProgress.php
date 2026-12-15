<?php

namespace App\Services\Training;

use App\Enums\Position;
use App\Models\Category;
use App\Models\ChecklistItem;
use App\Models\Evaluation;
use App\Models\QuizAttempt;
use App\Models\Section;
use App\Models\Trainee;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TraineeProgress
{
    /** @var array<string, Collection<int, int>> */
    private array $leafIds = [];

    /** @var Collection<int, int>|null */
    private ?Collection $uncountedIds = null;

    /**
     * IDs of leaf checklist items (those with no sub-items) in published
     * stations. Only leaves count toward completion, so a parent never
     * double-counts with its children; draft stations are excluded so their
     * unfinished content never affects completion totals or reports. Optional
     * items and stations (counts_toward_progress off) are left out too.
     *
     * Each position has its own content, so pass the position to get just
     * that curriculum; without one, every position's items are returned.
     *
     * @return Collection<int, int>
     */
    public function leafItemIds(?Position $position = null): Collection
    {
        return $this->leafIds[$position?->value ?? '*'] ??= ChecklistItem::query()
            ->whereDoesntHave('children')
            ->where('counts_toward_progress', true)
            ->whereHas('category.section', fn ($query) => $query
                ->published()
                ->counted()
                ->when($position !== null, fn ($inner) => $inner->forPosition($position)))
            ->pluck('id');
    }

    /**
     * How many countable items each trainee is working through — the size of
     * their own position's curriculum — keyed by trainee id.
     *
     * @param  Collection<int, int>|array<int, int>  $traineeIds
     * @return array<int, int>
     */
    public function leafTotals(Collection|array $traineeIds): array
    {
        $ids = collect($traineeIds);
        $positions = Trainee::query()->whereIn('id', $ids)->pluck('position', 'id');

        $totals = [];
        foreach ($ids as $id) {
            $totals[$id] = $this->leafItemIds(Position::forContent($positions[$id] ?? null))->count();
        }

        return $totals;
    }

    /**
     * The combined size of every given trainee's own curriculum — the
     * denominator for a completion percentage across several trainees.
     *
     * @param  Collection<int, int>|array<int, int>  $traineeIds
     */
    public function leafTotalFor(Collection|array $traineeIds): int
    {
        return array_sum($this->leafTotals($traineeIds));
    }

    /**
     * IDs of every item (leaf or parent) that is optional — flagged itself, or
     * inside an optional station. They can still be checked off and rated, but
     * never count toward a score, so rating queries leave them out.
     *
     * @return Collection<int, int>
     */
    public function uncountedItemIds(): Collection
    {
        return $this->uncountedIds ??= ChecklistItem::query()
            ->where('counts_toward_progress', false)
            ->orWhereHas('category.section', fn ($query) => $query->where('counts_toward_progress', false))
            ->pluck('id');
    }

    /**
     * Completion + average rating per trainee, keyed by trainee id.
     *
     * @param  Collection<int, int>|array<int, int>  $traineeIds
     * @return array<int, array{completed: int, total: int, average_rating: float|null}>
     */
    public function rosterStats(Collection|array $traineeIds): array
    {
        $ids = collect($traineeIds);
        $positions = Trainee::query()->whereIn('id', $ids)->pluck('position', 'id');

        // Each trainee is measured against their own position's curriculum, so
        // completed items are counted per position group.
        $completed = collect();
        $totals = [];
        $idsByPosition = $ids->groupBy(fn ($id): string => Position::forContent($positions[$id] ?? null)->value);

        foreach ($idsByPosition as $positionValue => $groupIds) {
            $leafIds = $this->leafItemIds(Position::from($positionValue));

            foreach ($groupIds as $id) {
                $totals[$id] = $leafIds->count();
            }

            Evaluation::query()
                ->whereIn('trainee_id', $groupIds)
                ->where('completed', true)
                ->whereIn('checklist_item_id', $leafIds)
                ->selectRaw('trainee_id, count(*) as aggregate')
                ->groupBy('trainee_id')
                ->pluck('aggregate', 'trainee_id')
                ->each(fn ($count, $traineeId) => $completed->put($traineeId, $count));
        }

        $averages = Evaluation::query()
            ->whereIn('trainee_id', $ids)
            ->whereNotNull('rating')
            ->whereNotIn('checklist_item_id', $this->uncountedItemIds())
            ->selectRaw('trainee_id, avg(rating) as aggregate')
            ->groupBy('trainee_id')
            ->pluck('aggregate', 'trainee_id');

        $stats = [];
        foreach ($ids as $id) {
            $stats[$id] = [
                'completed' => (int) ($completed[$id] ?? 0),
                'total' => $totals[$id] ?? 0,
                'average_rating' => isset($averages[$id])
                    ? round((float) $averages[$id], 1)
                    : null,
            ];
        }

        return $stats;
    }

    /**
     * The full section tree with each item's evaluation merged in, plus the
     * current step (first incomplete leaf in order) and headline stats.
     * Pending quiz links are only included when the viewer may share them.
     *
     * @return array{sections: array<int, mixed>, currentStepId: int|null, stats: array{completed: int, total: int, average_rating: float|null}}
     */
    public function detail(Trainee $trainee, bool $canShareQuizLinks = false): array
    {
        // Only the trainee's own position's stations — each position has its
        // own Content Builder.
        $sections = Section::ordered()->published()->forPosition($trainee->contentPosition())->with([
            'categories' => fn ($query) => $query->orderBy('order'),
            'categories.items.media',
            // Recursive so arbitrarily deep sub-items don't cost a query each.
            'categories.items.childrenRecursive',
            'quiz.questions',
        ])->get();

        $evaluations = $trainee->evaluations()->get()->keyBy('checklist_item_id');
        // The trainee's most recent link per station, across every version of
        // that station's quiz (newest version first, then newest link).
        $quizAttempts = $trainee->quizAttempts()
            ->with('quiz:id,section_id,version')
            ->get()
            ->sortByDesc(fn (QuizAttempt $attempt): array => [$attempt->quiz->version, $attempt->sent_at->getTimestamp()])
            ->unique(fn (QuizAttempt $attempt): int => $attempt->quiz->section_id)
            ->keyBy(fn (QuizAttempt $attempt): int => $attempt->quiz->section_id);
        $currentStepId = null;
        // Optional items stay visible and checkable but are never the "current
        // step" and never feed an average.
        $uncounted = $this->uncountedItemIds()->flip();

        $mapItem = function (ChecklistItem $item) use (&$mapItem, $evaluations, &$currentStepId, $uncounted): array {
            $children = $item->childrenRecursive->map($mapItem)->all();
            $evaluation = $evaluations->get($item->id);
            $completed = (bool) $evaluation?->completed;

            if (count($children) === 0 && ! $completed && $currentStepId === null && ! $uncounted->has($item->id)) {
                $currentStepId = $item->id;
            }

            return [
                'id' => $item->id,
                'category_id' => $item->category_id,
                'parent_id' => $item->parent_id,
                'title' => $item->title,
                'content' => $item->content,
                'importance' => $item->importance,
                'requires_rating' => $item->requires_rating,
                'counts_toward_progress' => $item->counts_toward_progress,
                'order' => $item->order,
                'media' => $item->media,
                'children' => $children,
                'evaluation' => $evaluation ? [
                    'completed' => (bool) $evaluation->completed,
                    'rating' => $evaluation->rating,
                    'notes' => $evaluation->notes,
                ] : null,
            ];
        };

        // Collect the non-null scores under a set of items (recursing sub-items).
        $collectRatings = function ($items) use (&$collectRatings, $evaluations, $uncounted): array {
            $ratings = [];
            foreach ($items as $item) {
                $evaluation = $evaluations->get($item->id);
                if ($evaluation && $evaluation->rating !== null && ! $uncounted->has($item->id)) {
                    $ratings[] = (int) $evaluation->rating;
                }
                $ratings = array_merge($ratings, $collectRatings($item->childrenRecursive));
            }

            return $ratings;
        };

        $average = fn (array $ratings): ?float => $ratings === []
            ? null
            : round(array_sum($ratings) / count($ratings), 1);

        $sectionsData = $sections->map(function (Section $section) use ($mapItem, $collectRatings, $average, $quizAttempts, $canShareQuizLinks): array {
            $sectionRatings = [];

            $categories = $section->categories->map(function (Category $category) use ($mapItem, $collectRatings, $average, &$sectionRatings): array {
                $categoryRatings = $collectRatings($category->items);
                $sectionRatings = array_merge($sectionRatings, $categoryRatings);

                return [
                    'id' => $category->id,
                    'title' => $category->title,
                    'description' => $category->description,
                    'color' => $category->color,
                    'average_rating' => $average($categoryRatings),
                    'items' => $category->items->map($mapItem)->all(),
                ];
            })->all();

            return [
                'id' => $section->id,
                'title' => $section->title,
                'description' => $section->description,
                'icon' => $section->icon,
                'counts_toward_progress' => $section->counts_toward_progress,
                'pie_content_review' => $section->pie_content_review,
                'screen_to_shoulder' => $section->screen_to_shoulder,
                'hands_on_shifts' => $section->hands_on_shifts,
                'average_rating' => $average($sectionRatings),
                'categories' => $categories,
                'quiz' => $this->quizStatus($section, $quizAttempts, $canShareQuizLinks),
            ];
        })->all();

        return [
            'sections' => $sectionsData,
            'currentStepId' => $currentStepId,
            'stats' => $this->rosterStats([$trainee->id])[$trainee->id],
        ];
    }

    /**
     * A section's quiz status for the trainee page — safe for any viewer
     * (assigned manager or super admin) since it never includes the score or
     * answers, only whether it's been sent/completed. The shareable link is
     * included only while pending, and only for viewers allowed to share it.
     * Full results live only in the training-team-only Quiz Results view.
     *
     * `attempt` is the trainee's latest link for this station, whichever
     * version it was sent for; `is_outdated` means the quiz has been edited
     * since, so a link for the current version can be sent.
     *
     * @param  Collection<int, QuizAttempt>  $latestAttemptBySectionId
     * @return array{id: int, version: int, questions_count: int, is_outdated: bool, attempt: array{status: 'not_started'|'in_progress'|'completed', link: string|null, flagged: bool, version: int}|null}|null
     */
    private function quizStatus(Section $section, Collection $latestAttemptBySectionId, bool $canShareQuizLinks): ?array
    {
        $quiz = $section->quiz;

        if (! $quiz) {
            return null;
        }

        $attempt = $latestAttemptBySectionId->get($section->id);

        return [
            'id' => $quiz->id,
            'version' => $quiz->version,
            'questions_count' => $quiz->questions->count(),
            'is_outdated' => $attempt !== null && $attempt->quiz_id !== $quiz->id,
            'attempt' => $attempt ? [
                'status' => $attempt->status()->value,
                'link' => $canShareQuizLinks && ! $attempt->isCompleted() ? route('quiz.show', $attempt->token) : null,
                'flagged' => $attempt->isFlaggedAsMisdirected(),
                'version' => $attempt->quiz->version,
            ] : null,
        ];
    }

    /**
     * Minimal Section → Category → leaf-item tree (published stations only,
     * no evaluation data) for the Development Plan picker's checkbox list.
     * Limited to one position's content, so a plan only ever draws on the
     * curriculum the employee actually follows.
     *
     * @return array<int, array{id: int, title: string, categories: array<int, array{id: int, title: string, items: array<int, array{id: int, title: string}>}>}>
     */
    public function pickerTree(Position $position): array
    {
        $sections = Section::ordered()->published()->forPosition($position)->with([
            'categories' => fn ($query) => $query->orderBy('order'),
            'categories.checklistItems' => fn ($query) => $query
                ->whereDoesntHave('children')
                ->orderBy('order'),
        ])->get();

        return $sections->map(fn (Section $section): array => [
            'id' => $section->id,
            'title' => $section->title,
            'categories' => $section->categories->map(fn (Category $category): array => [
                'id' => $category->id,
                'title' => $category->title,
                'items' => $category->checklistItems->map(fn (ChecklistItem $item): array => [
                    'id' => $item->id,
                    'title' => $item->title,
                ])->all(),
            ])->all(),
        ])->all();
    }

    /**
     * A trainee's curated Development Plan, grouped into the same
     * Section → Category → item tree shape as `detail()` (so the frontend
     * can render it with the exact same section/category UI as the standard
     * checklist) but containing only this trainee's picked items, plus
     * completion within just this subset.
     *
     * @return array{sections: array<int, mixed>, stats: array{completed: int, total: int}}
     */
    public function developmentPlan(Trainee $trainee): array
    {
        $items = $trainee->developmentItems()
            ->with(['media', 'category.section'])
            ->orderBy('checklist_items.order')
            ->get();

        $evaluations = $trainee->evaluations()
            ->whereIn('checklist_item_id', $items->pluck('id'))
            ->get()
            ->keyBy('checklist_item_id');

        $mapItem = fn (ChecklistItem $item): array => [
            'id' => $item->id,
            'category_id' => $item->category_id,
            'parent_id' => $item->parent_id,
            'title' => $item->title,
            'content' => $item->content,
            'importance' => $item->importance,
            'requires_rating' => $item->requires_rating,
            'counts_toward_progress' => $item->counts_toward_progress,
            'order' => $item->order,
            'media' => $item->media,
            'children' => [],
            'evaluation' => ($evaluation = $evaluations->get($item->id)) ? [
                'completed' => (bool) $evaluation->completed,
                'rating' => $evaluation->rating,
                'notes' => $evaluation->notes,
            ] : null,
        ];

        // Average of only the rated items among the given set — same
        // approach as detail()'s collectRatings, just scoped to a flat list
        // since plan items are always leaves.
        $average = function (Collection $categoryItems) use ($evaluations): ?float {
            $ratings = $categoryItems
                ->map(fn (ChecklistItem $item) => $evaluations->get($item->id)?->rating)
                ->filter(fn (?int $rating): bool => $rating !== null);

            return $ratings->isEmpty() ? null : round($ratings->average(), 1);
        };

        $sections = [];

        foreach ($items->groupBy(fn (ChecklistItem $item) => $item->category->section_id) as $sectionItems) {
            $section = $sectionItems->first()->category->section;
            $categories = [];

            foreach ($sectionItems->groupBy('category_id') as $categoryItems) {
                $category = $categoryItems->first()->category;

                $categories[] = [
                    'order' => $category->order,
                    'data' => [
                        'id' => $category->id,
                        'title' => $category->title,
                        'description' => $category->description,
                        'color' => $category->color,
                        'average_rating' => $average($categoryItems),
                        'items' => $categoryItems->sortBy('order')->map($mapItem)->values()->all(),
                    ],
                ];
            }

            usort($categories, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

            $sections[] = [
                'order' => $section->order,
                'data' => [
                    'id' => $section->id,
                    'title' => $section->title,
                    'description' => $section->description,
                    'icon' => $section->icon,
                    'counts_toward_progress' => $section->counts_toward_progress,
                    'pie_content_review' => $section->pie_content_review,
                    'screen_to_shoulder' => $section->screen_to_shoulder,
                    'hands_on_shifts' => $section->hands_on_shifts,
                    'average_rating' => $average($sectionItems),
                    'categories' => array_map(fn (array $c): array => $c['data'], $categories),
                    'quiz' => null,
                ],
            ];
        }

        usort($sections, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return [
            'sections' => array_map(fn (array $s): array => $s['data'], $sections),
            'stats' => [
                'completed' => $evaluations->filter(fn (Evaluation $e): bool => (bool) $e->completed)->count(),
                'total' => $items->count(),
            ],
        ];
    }

    /**
     * Per-trainee completed/total within EACH trainee's own Development Plan
     * (unlike `rosterStats()`, "total" varies per trainee — everyone's plan
     * is a different curated subset). Used by the Dashboard's Development
     * Zone panel.
     *
     * @param  Collection<int, int>|array<int, int>  $traineeIds
     * @return array<int, array{completed: int, total: int}>
     */
    public function developmentStats(Collection|array $traineeIds): array
    {
        $ids = collect($traineeIds);

        if ($ids->isEmpty()) {
            return [];
        }

        $totals = DB::table('development_plan_items')
            ->whereIn('trainee_id', $ids)
            ->selectRaw('trainee_id, count(*) as aggregate')
            ->groupBy('trainee_id')
            ->pluck('aggregate', 'trainee_id');

        $completed = DB::table('development_plan_items')
            ->join('evaluations', function ($join): void {
                $join->on('evaluations.trainee_id', '=', 'development_plan_items.trainee_id')
                    ->on('evaluations.checklist_item_id', '=', 'development_plan_items.checklist_item_id');
            })
            ->whereIn('development_plan_items.trainee_id', $ids)
            ->where('evaluations.completed', true)
            ->selectRaw('development_plan_items.trainee_id as trainee_id, count(*) as aggregate')
            ->groupBy('development_plan_items.trainee_id')
            ->pluck('aggregate', 'trainee_id');

        $stats = [];
        foreach ($ids as $id) {
            $stats[$id] = [
                'completed' => (int) ($completed[$id] ?? 0),
                'total' => (int) ($totals[$id] ?? 0),
            ];
        }

        return $stats;
    }
}
