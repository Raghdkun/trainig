<?php

namespace Tests\Feature\Training;

use App\Enums\MediaType;
use App\Enums\Position;
use App\Models\Category;
use App\Models\ChecklistItem;
use App\Models\MediaItem;
use App\Models\Quiz;
use App\Models\Section;
use App\Models\Trainee;
use App\Models\User;
use App\Services\Training\TraineeProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The one-off "copy Crew Member content into an empty position" action.
 */
class CopyPositionContentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->admin = User::factory()->superAdmin()->create();
    }

    private function copy(Position $from, Position $to): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('training.sections.copy'), [
            'from' => $from->value,
            'to' => $to->value,
        ]);
    }

    /**
     * A Crew Member curriculum with a station holding a nested item, a link,
     * an uploaded file and a quiz, plus a draft station.
     *
     * @return array{section: Section, parent: ChecklistItem, child: ChecklistItem, file: MediaItem, link: MediaItem}
     */
    private function crewContent(): array
    {
        $section = Section::factory()->published()->create(['title' => 'Front Counter', 'order' => 1]);
        $category = Category::factory()->create(['section_id' => $section->id, 'title' => 'Greeting', 'color' => 'rose']);
        $parent = ChecklistItem::factory()->create(['category_id' => $category->id, 'title' => 'Welcome guests', 'order' => 0]);
        $child = ChecklistItem::factory()->child($parent)->create(['title' => 'Smile', 'order' => 0]);

        Storage::disk('public')->put("training/media/{$parent->id}/guide.pdf", 'pdf-bytes');
        $file = MediaItem::factory()->create([
            'checklist_item_id' => $parent->id,
            'type' => MediaType::File,
            'url' => null,
            'path' => "training/media/{$parent->id}/guide.pdf",
            'label' => 'Guide',
        ]);
        $link = MediaItem::factory()->link()->create(['checklist_item_id' => $child->id, 'url' => 'https://example.com/a']);

        Quiz::factory()->withQuestions(3)->create(['section_id' => $section->id]);
        Section::factory()->draft()->create(['title' => 'Unfinished', 'order' => 2]);

        return compact('section', 'parent', 'child', 'file', 'link');
    }

    public function test_it_copies_every_station_with_its_whole_structure(): void
    {
        $source = $this->crewContent();

        $this->copy(Position::CrewMember, Position::CrewLeader)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('training.sections.index', ['position' => 'Crew Leader']));

        $copies = Section::forPosition(Position::CrewLeader)->ordered()->get();
        $this->assertSame(['Front Counter', 'Unfinished'], $copies->pluck('title')->all());
        // Status is kept, so the published station is live straight away.
        $this->assertSame(['published', 'draft'], $copies->map(fn (Section $s): string => $s->status->value)->all());

        $category = $copies[0]->categories()->firstOrFail();
        $this->assertSame(['Greeting', 'rose'], [$category->title, $category->color]);

        $parent = $category->items()->firstOrFail();
        $this->assertSame('Welcome guests', $parent->title);
        $this->assertNotSame($source['parent']->id, $parent->id);

        $child = $parent->children()->firstOrFail();
        $this->assertSame('Smile', $child->title);
        $this->assertSame($parent->id, $child->parent_id);
        $this->assertSame($category->id, $child->category_id);

        $this->assertSame('https://example.com/a', $child->media()->firstOrFail()->url);
    }

    public function test_the_source_position_is_left_untouched(): void
    {
        $this->crewContent();
        $before = Section::forPosition(Position::CrewMember)->count();

        $this->copy(Position::CrewMember, Position::AssistantManager)->assertSessionHasNoErrors();

        $this->assertSame($before, Section::forPosition(Position::CrewMember)->count());
        $this->assertSame(2, Section::forPosition(Position::AssistantManager)->count());
    }

    public function test_the_live_quiz_is_copied_as_a_fresh_version_one(): void
    {
        $source = $this->crewContent();
        $source['section']->quiz->update(['version' => 3]);

        $this->copy(Position::CrewMember, Position::CrewLeader)->assertSessionHasNoErrors();

        $quiz = Section::forPosition(Position::CrewLeader)->where('title', 'Front Counter')->firstOrFail()->quiz;
        $this->assertNotNull($quiz);
        $this->assertSame(1, $quiz->version);
        $this->assertCount(3, $quiz->questions);
        $this->assertTrue($quiz->questions->every(fn ($question): bool => $question->options->isNotEmpty()));
        $this->assertSame(0, $quiz->attempts()->count());
    }

    public function test_uploaded_files_get_their_own_copy_so_deleting_one_keeps_the_other(): void
    {
        $source = $this->crewContent();

        $this->copy(Position::CrewMember, Position::CrewLeader)->assertSessionHasNoErrors();

        $copied = MediaItem::where('type', MediaType::File)->where('id', '!=', $source['file']->id)->firstOrFail();
        $this->assertNotSame($source['file']->path, $copied->path);
        Storage::disk('public')->assertExists($copied->path);
        $this->assertSame('pdf-bytes', Storage::disk('public')->get($copied->path));

        $this->actingAs($this->admin)->delete(route('training.media.destroy', $copied))->assertSessionHasNoErrors();

        Storage::disk('public')->assertMissing($copied->path);
        Storage::disk('public')->assertExists($source['file']->path);
    }

    public function test_the_copy_is_independent_of_the_original_afterwards(): void
    {
        $source = $this->crewContent();
        $this->copy(Position::CrewMember, Position::CrewLeader)->assertSessionHasNoErrors();

        $leaderItem = ChecklistItem::where('title', 'Welcome guests')->where('id', '!=', $source['parent']->id)->firstOrFail();
        $leaderItem->update(['title' => 'Changed for leaders']);

        $this->assertSame('Welcome guests', $source['parent']->refresh()->title);
    }

    public function test_an_attachment_whose_file_is_already_missing_is_skipped_not_fatal(): void
    {
        $source = $this->crewContent();
        Storage::disk('public')->delete($source['file']->path);

        $this->copy(Position::CrewMember, Position::CrewLeader)->assertSessionHasNoErrors();

        $this->assertSame(1, MediaItem::where('type', MediaType::File)->count());
        $this->assertSame(2, Section::forPosition(Position::CrewLeader)->count());
    }

    public function test_trainees_of_the_target_position_see_the_copied_content(): void
    {
        $this->crewContent();
        $this->copy(Position::CrewMember, Position::CrewLeader)->assertSessionHasNoErrors();

        $leader = Trainee::factory()->forPosition(Position::CrewLeader)->create();
        $detail = app(TraineeProgress::class)->detail($leader);

        $this->assertSame(['Front Counter'], array_column($detail['sections'], 'title'));
        $this->assertSame(0, $detail['stats']['completed']);
        // Only leaf items count, and the parent item has a sub-item.
        $this->assertSame(1, $detail['stats']['total']);
    }

    public function test_it_refuses_to_copy_into_a_position_that_already_has_content(): void
    {
        $this->crewContent();
        Section::factory()->forPosition(Position::CrewLeader)->create(['title' => 'Existing']);

        $this->copy(Position::CrewMember, Position::CrewLeader)->assertSessionHasErrors('to');

        $this->assertSame(['Existing'], Section::forPosition(Position::CrewLeader)->pluck('title')->all());
    }

    public function test_running_it_twice_does_not_duplicate_the_content(): void
    {
        $this->crewContent();

        $this->copy(Position::CrewMember, Position::CrewLeader)->assertSessionHasNoErrors();
        $this->copy(Position::CrewMember, Position::CrewLeader)->assertSessionHasErrors('to');

        $this->assertSame(2, Section::forPosition(Position::CrewLeader)->count());
    }

    public function test_it_refuses_an_empty_source_or_the_same_position(): void
    {
        $this->copy(Position::CrewLeader, Position::AssistantManager)->assertSessionHasErrors('from');

        $this->crewContent();
        $this->copy(Position::CrewMember, Position::CrewMember)->assertSessionHasErrors('to');
    }

    public function test_managers_cannot_copy_content(): void
    {
        $this->crewContent();
        $manager = User::factory()->manager()->create();

        $this->actingAs($manager)
            ->post(route('training.sections.copy'), ['from' => 'Crew Member', 'to' => 'Crew Leader'])
            ->assertForbidden();

        $this->assertSame(0, Section::forPosition(Position::CrewLeader)->count());
    }

    public function test_content_added_to_one_position_after_the_copy_stays_there(): void
    {
        $this->crewContent();
        $this->copy(Position::CrewMember, Position::CrewLeader)->assertSessionHasNoErrors();
        $this->copy(Position::CrewMember, Position::AssistantManager)->assertSessionHasNoErrors();

        $this->actingAs($this->admin)
            ->post(route('training.sections.store'), ['title' => 'Leader only', 'position' => 'Crew Leader'])
            ->assertSessionHasNoErrors();

        $this->assertNotNull(Section::forPosition(Position::CrewLeader)->firstWhere('title', 'Leader only'));
        $this->assertNull(Section::forPosition(Position::CrewMember)->firstWhere('title', 'Leader only'));
        $this->assertNull(Section::forPosition(Position::AssistantManager)->firstWhere('title', 'Leader only'));
    }

    public function test_the_builder_offers_the_copy_only_to_an_empty_position(): void
    {
        $this->withoutVite();
        $this->crewContent();

        $this->actingAs($this->admin)
            ->get(route('training.sections.index', ['position' => 'Crew Leader']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('copySource', ['value' => 'Crew Member', 'label' => 'Content – Crew Member', 'stations' => 2])
            );

        $this->actingAs($this->admin)
            ->get(route('training.sections.index', ['position' => 'Crew Member']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('copySource', null));

        $this->copy(Position::CrewMember, Position::CrewLeader);

        $this->actingAs($this->admin)
            ->get(route('training.sections.index', ['position' => 'Crew Leader']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('copySource', null));
    }
}
