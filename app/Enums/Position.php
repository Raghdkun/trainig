<?php

namespace App\Enums;

/**
 * A trainee's position. Backed by the readable name (what's stored in
 * `trainees.position`) so every page that prints the position keeps working
 * unchanged, and so legacy free-text values can sit alongside these.
 */
enum Position: string
{
    case CrewMember = 'Crew Member';
    case CrewLeader = 'Crew Leader';
    case AssistantManager = 'Assistant Manager';

    public function code(): string
    {
        return match ($this) {
            self::CrewMember => 'CM',
            self::CrewLeader => 'CL',
            self::AssistantManager => 'AM',
        };
    }

    /** "CM – Crew Member", as shown in the position picker. */
    public function optionLabel(): string
    {
        return "{$this->code()} – {$this->value}";
    }

    /** "Content – Crew Leader", the name of this position's Content Builder. */
    public function contentLabel(): string
    {
        return "Content – {$this->value}";
    }

    /**
     * The position whose training content a stored trainee position follows.
     * An older free-text position (from before the fixed list) or none at
     * all falls back to Crew Member, the original curriculum.
     */
    public static function forContent(?string $stored): self
    {
        return $stored === null ? self::CrewMember : (self::tryFrom($stored) ?? self::CrewMember);
    }

    /**
     * Every position has its own Content Builder, including Assistant Manager
     * even while it's switched off in the trainee picker — so its content can
     * be prepared ahead of time.
     *
     * @return list<array{value: string, label: string, code: string}>
     */
    public static function contentOptions(): array
    {
        return array_map(fn (self $position): array => [
            'value' => $position->value,
            'label' => $position->contentLabel(),
            'code' => $position->code(),
        ], self::cases());
    }

    /**
     * Whether this position can be picked for new trainees. Assistant Manager
     * is offered by default; set TRAINING_ASSISTANT_MANAGER_ENABLED=false to
     * hide it again — no code change needed.
     */
    public function isEnabled(): bool
    {
        return match ($this) {
            self::AssistantManager => (bool) config('training.assistant_manager_enabled'),
            default => true,
        };
    }

    /**
     * @return list<self>
     */
    public static function enabled(): array
    {
        return array_values(array_filter(self::cases(), fn (self $position): bool => $position->isEnabled()));
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $position): array => [
            'value' => $position->value,
            'label' => $position->optionLabel(),
        ], self::enabled());
    }
}
