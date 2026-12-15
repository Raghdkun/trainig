<?php

namespace App\Actions\Training;

use App\Enums\MediaType;
use App\Enums\Position;
use App\Models\Category;
use App\Models\ChecklistItem;
use App\Models\MediaItem;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use App\Models\QuizQuestionOption;
use App\Models\Section;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Seeds one position's Content Builder with a copy of another's — a one-off
 * starting point, after which the two are completely independent.
 *
 * Everything under each station is duplicated (categories, items and
 * sub-items, media, and the live quiz). Uploaded files are copied to their
 * own path, so deleting an attachment in one position never breaks the other.
 * Trainee progress, quiz links and results are never copied.
 */
class CopyPositionContent
{
    /**
     * @return array{stations: int, items: int, skipped_files: int}
     *
     * @throws ValidationException when the target already has content (a second
     *                             run would just duplicate every station) or the source has none.
     */
    public function handle(Position $from, Position $to): array
    {
        if ($from === $to) {
            throw ValidationException::withMessages(['to' => __('Choose a different position to copy into.')]);
        }

        if (Section::forPosition($to)->exists()) {
            throw ValidationException::withMessages([
                'to' => __(':position already has content, so nothing was copied.', ['position' => $to->contentLabel()]),
            ]);
        }

        $sections = Section::forPosition($from)
            ->ordered()
            ->with([
                'categories.checklistItems.media',
                'quiz.questions.options',
            ])
            ->get();

        if ($sections->isEmpty()) {
            throw ValidationException::withMessages([
                'from' => __(':position has no content to copy.', ['position' => $from->contentLabel()]),
            ]);
        }

        $summary = ['stations' => 0, 'items' => 0, 'skipped_files' => 0];

        /** @var list<string> $copiedFiles */
        $copiedFiles = [];

        try {
            DB::transaction(function () use ($sections, $to, &$summary, &$copiedFiles): void {
                $order = (int) Section::max('order');

                foreach ($sections as $section) {
                    $copy = $section->replicate(['order', 'position']);
                    $copy->position = $to;
                    $copy->order = ++$order;
                    $copy->save();
                    $summary['stations']++;

                    foreach ($section->categories as $category) {
                        $this->copyCategory($category, $copy, $summary, $copiedFiles);
                    }

                    if ($section->quiz) {
                        $this->copyQuiz($section->quiz, $copy);
                    }
                }
            });
        } catch (Throwable $exception) {
            // The database work rolled back; don't leave orphaned files behind.
            Storage::disk('public')->delete($copiedFiles);

            throw $exception;
        }

        return $summary;
    }

    /**
     * @param  array{stations: int, items: int, skipped_files: int}  $summary
     * @param  list<string>  $copiedFiles
     */
    private function copyCategory(Category $category, Section $target, array &$summary, array &$copiedFiles): void
    {
        $copy = $category->replicate(['section_id']);
        $copy->section_id = $target->id;
        $copy->save();

        // Parents before children, so each sub-item can point at its new parent.
        $byParent = $category->checklistItems->groupBy(fn (ChecklistItem $item): int => (int) $item->parent_id);

        $this->copyItems($byParent, 0, null, $copy, $summary, $copiedFiles);
    }

    /**
     * @param  Collection<int, Collection<int, ChecklistItem>>  $byParent
     * @param  array{stations: int, items: int, skipped_files: int}  $summary
     * @param  list<string>  $copiedFiles
     */
    private function copyItems($byParent, int $oldParentId, ?int $newParentId, Category $target, array &$summary, array &$copiedFiles): void
    {
        foreach ($byParent->get($oldParentId, collect())->sortBy('order') as $item) {
            $copy = $item->replicate(['category_id', 'parent_id']);
            $copy->category_id = $target->id;
            $copy->parent_id = $newParentId;
            $copy->save();
            $summary['items']++;

            foreach ($item->media as $media) {
                $this->copyMedia($media, $copy, $summary, $copiedFiles);
            }

            $this->copyItems($byParent, $item->id, $copy->id, $target, $summary, $copiedFiles);
        }
    }

    /**
     * @param  array{stations: int, items: int, skipped_files: int}  $summary
     * @param  list<string>  $copiedFiles
     */
    private function copyMedia(MediaItem $media, ChecklistItem $target, array &$summary, array &$copiedFiles): void
    {
        $copy = $media->replicate(['checklist_item_id', 'path']);
        $copy->checklist_item_id = $target->id;

        if ($media->type !== MediaType::Link && $media->path) {
            $disk = Storage::disk('public');
            $newPath = "training/media/{$target->id}/".basename($media->path);

            // A file already missing from disk is a broken attachment; leave
            // it behind rather than copy a row that can't be opened.
            if (! $disk->exists($media->path) || ! $disk->copy($media->path, $newPath)) {
                $summary['skipped_files']++;

                return;
            }

            $copiedFiles[] = $newPath;
            $copy->path = $newPath;
        }

        $copy->save();
    }

    private function copyQuiz(Quiz $quiz, Section $target): void
    {
        // The copy starts at version 1: it has no links or results of its own.
        $copy = $quiz->replicate(['section_id', 'version', 'retired_at']);
        $copy->section_id = $target->id;
        $copy->version = 1;
        $copy->retired_at = null;
        $copy->save();

        foreach ($quiz->questions as $question) {
            /** @var QuizQuestion $questionCopy */
            $questionCopy = $question->replicate(['quiz_id']);
            $questionCopy->quiz_id = $copy->id;
            $questionCopy->save();

            foreach ($question->options as $option) {
                /** @var QuizQuestionOption $optionCopy */
                $optionCopy = $option->replicate(['quiz_question_id']);
                $optionCopy->quiz_question_id = $questionCopy->id;
                $optionCopy->save();
            }
        }
    }
}
