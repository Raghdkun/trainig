<?php

namespace App\Http\Controllers\Training;

use App\Actions\Training\CopyPositionContent;
use App\Enums\Position;
use App\Enums\SectionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Training\CopyPositionContentRequest;
use App\Http\Requests\Training\ReorderRequest;
use App\Http\Requests\Training\SectionRequest;
use App\Models\Category;
use App\Models\Section;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SectionController extends Controller
{
    /**
     * Builder home for one position's content (Crew Member unless another is
     * asked for): its sections with category/item counts, optionally filtered
     * to just drafts or published stations.
     */
    public function index(Request $request): Response
    {
        $status = SectionStatus::tryFrom((string) $request->query('status'));
        $position = Position::tryFrom((string) $request->query('position')) ?? Position::CrewMember;

        $sections = Section::ordered()
            ->forPosition($position)
            ->when($status, fn ($query) => $query->where('status', $status))
            ->withCount(['categories', 'checklistItems'])
            ->get();

        return Inertia::render('training/builder/index', [
            'sections' => $sections,
            'position' => ['value' => $position->value, 'label' => $position->contentLabel(), 'code' => $position->code()],
            'positionOptions' => Position::contentOptions(),
            'copySource' => $this->copySource($position),
            'filters' => ['status' => $status?->value],
            'statusCounts' => [
                'all' => Section::forPosition($position)->count(),
                'draft' => Section::forPosition($position)->draft()->count(),
                'published' => Section::forPosition($position)->published()->count(),
            ],
        ]);
    }

    /**
     * Crew Member content is the original curriculum, so an empty position can
     * start from a copy of it. Offered only while the position has no
     * stations of its own.
     *
     * @return array{value: string, label: string, stations: int}|null
     */
    private function copySource(Position $position): ?array
    {
        $source = Position::CrewMember;

        if ($position === $source || Section::forPosition($position)->exists()) {
            return null;
        }

        $stations = Section::forPosition($source)->count();

        return $stations === 0 ? null : [
            'value' => $source->value,
            'label' => $source->contentLabel(),
            'stations' => $stations,
        ];
    }

    /**
     * One-off: fill an empty position with a copy of another's content. They
     * are independent afterwards.
     */
    public function copy(CopyPositionContentRequest $request, CopyPositionContent $copyContent): RedirectResponse
    {
        $summary = $copyContent->handle($request->from(), $request->to());

        $message = __('Copied :stations stations (:items items) from :from.', [
            'stations' => $summary['stations'],
            'items' => $summary['items'],
            'from' => $request->from()->contentLabel(),
        ]);

        if ($summary['skipped_files'] > 0) {
            $message .= ' '.__(':count attachment(s) could not be copied because the original file is missing.', [
                'count' => $summary['skipped_files'],
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('training.sections.index', ['position' => $request->to()->value]);
    }

    /**
     * Deep builder for a single section: its categories, items, sub-items, media.
     */
    public function edit(Section $section): Response
    {
        $section->load([
            'categories' => fn ($query) => $query->orderBy('order'),
            'categories.items.children.media',
            'categories.items.media',
            // How many links the live version has been sent as — edits after
            // that create a new version (see ReviseQuiz).
            'quiz' => fn ($query) => $query->withCount('attempts'),
            'quiz.questions.options',
        ]);

        return Inertia::render('training/builder/section', [
            'section' => $section,
            'position' => [
                'value' => $section->position->value,
                'label' => $section->position->contentLabel(),
                'code' => $section->position->code(),
            ],
            'moveTargets' => $this->moveTargets($section->position),
        ]);
    }

    /**
     * Lightweight section → category tree used by the builder's bulk-move
     * pickers. Only the same position's stations: content never crosses into
     * another position's curriculum.
     *
     * @return array<int, array{id: int, title: string, categories: array<int, array{id: int, title: string}>}>
     */
    private function moveTargets(Position $position): array
    {
        return Section::ordered()
            ->forPosition($position)
            ->with(['categories' => fn ($query) => $query->orderBy('order')])
            ->get()
            ->map(fn (Section $section): array => [
                'id' => $section->id,
                'title' => $section->title,
                'categories' => $section->categories
                    ->map(fn (Category $category): array => [
                        'id' => $category->id,
                        'title' => $category->title,
                    ])
                    ->all(),
            ])
            ->all();
    }

    public function store(SectionRequest $request): RedirectResponse
    {
        $section = Section::create([
            ...$request->validated(),
            'order' => (int) Section::max('order') + 1,
            'status' => SectionStatus::Draft,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Section created.')]);

        // Stay on the position's own builder the station was created in.
        return to_route('training.sections.index', ['position' => $section->position->value]);
    }

    public function update(SectionRequest $request, Section $section): RedirectResponse
    {
        $section->update($request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Section updated.')]);

        return back();
    }

    /**
     * Make a station visible to trainees/managers and countable in reports.
     */
    public function publish(Section $section): RedirectResponse
    {
        $section->update(['status' => SectionStatus::Published]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Station published.')]);

        return back();
    }

    /**
     * Pull a station back to draft — hidden from trainees/managers and
     * excluded from reports until republished.
     */
    public function unpublish(Section $section): RedirectResponse
    {
        $section->update(['status' => SectionStatus::Draft]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Station moved back to draft.')]);

        return back();
    }

    public function destroy(Section $section): RedirectResponse
    {
        $section->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Section deleted.')]);

        return to_route('training.sections.index', ['position' => $section->position->value]);
    }

    public function reorder(ReorderRequest $request): RedirectResponse
    {
        DB::transaction(function () use ($request): void {
            foreach ($request->orderedItems() as $item) {
                Section::whereKey($item['id'])->update(['order' => $item['order']]);
            }
        });

        return back();
    }
}
