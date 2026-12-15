export type Importance =
    | 'optional'
    | 'moderately_important'
    | 'highly_important';

export type MediaType = 'link' | 'file' | 'image' | 'video';

/** Upload constraints shared from the server (see MediaType::uploadLimits). */
export type MediaUploadLimit = { max_kb: number; accept: string };

export type MediaLimits = Partial<Record<MediaType, MediaUploadLimit>>;

export type MediaItem = {
    id: number;
    checklist_item_id: number;
    type: MediaType;
    url: string | null;
    path: string | null;
    label: string | null;
    order: number;
    display_url: string | null;
};

export type ChecklistItem = {
    id: number;
    category_id: number;
    parent_id: number | null;
    title: string;
    content: string | null;
    importance: Importance | null;
    requires_rating: boolean;
    /** Off = optional: left out of completion, score and reports. */
    counts_toward_progress: boolean;
    order: number;
    children?: ChecklistItem[];
    media?: MediaItem[];
};

export type Category = {
    id: number;
    section_id: number;
    title: string;
    description: string | null;
    color: string | null;
    order: number;
    items?: ChecklistItem[];
};

export type SectionStatus = 'draft' | 'published';

/** One position's Content Builder, e.g. { value: 'Crew Leader', label: 'Content – Crew Leader', code: 'CL' }. */
export type ContentPosition = { value: string; label: string; code: string };

/** The position whose content an empty position can start from a copy of. */
export type CopySource = { value: string; label: string; stations: number };

export type Section = {
    id: number;
    title: string;
    /** Which position's training content this station belongs to. */
    position: string;
    description: string | null;
    icon: string | null;
    order: number;
    status: SectionStatus;
    /** Off = optional station (e.g. Games): left out of completion, score and reports. */
    counts_toward_progress: boolean;
    pie_content_review: string | null;
    screen_to_shoulder: string | null;
    hands_on_shifts: string | null;
    categories?: Category[];
    categories_count?: number;
    checklist_items_count?: number;
    quiz?: Quiz | null;
};

export type SectionStatusCounts = {
    all: number;
    draft: number;
    published: number;
};

export type QuizQuestionOption = {
    id: number;
    text: string;
    is_correct: boolean;
    order: number;
};

export type QuizQuestionType = 'single' | 'multi';

export type QuizQuestion = {
    id: number;
    prompt: string;
    /** Shown to the trainee on their results after they submit. */
    explanation: string | null;
    type: QuizQuestionType;
    order: number;
    options: QuizQuestionOption[];
};

/**
 * The live version of a station's quiz, as authored in the Content Builder.
 * Once `attempts_count` > 0 the version is frozen: edits create the next one.
 */
export type Quiz = {
    id: number;
    section_id: number;
    version: number;
    attempts_count: number;
    questions: QuizQuestion[];
};

export type MoveTarget = {
    id: number;
    title: string;
    categories: { id: number; title: string }[];
};

export const IMPORTANCE_OPTIONS: { value: Importance; label: string }[] = [
    { value: 'optional', label: 'Optional' },
    { value: 'moderately_important', label: 'Moderately important' },
    { value: 'highly_important', label: 'Highly important' },
];

export type StoreOption = { id: number; name: string };

/** An enabled trainee position, e.g. { value: 'Crew Member', label: 'CM – Crew Member' }. */
export type PositionOption = { value: string; label: string };

export type StoreSwitcherContext = {
    canChoose: boolean;
    options: StoreOption[];
};

export type TraineeStats = {
    completed: number;
    total: number;
    average_rating: number | null;
};

export type TraineeSummary = {
    id: number;
    name: string;
    position: string | null;
    store: StoreOption;
    stats: TraineeStats;
    /** Only sent by the Trainees index (Y-m-d). */
    hired_at?: string | null;
    /** Only sent by the Trainees index. */
    archive_pending?: boolean;
    /** Only sent by the Trainees index; set once the trainee is archived. */
    archive_reason?: string | null;
};

export type TraineeDetail = {
    id: number;
    name: string;
    position: string | null;
    hired_at: string | null;
    store: StoreOption;
    managers: { id: number; name: string }[];
    archived_at: string | null;
    archived_by: { id: number; name: string } | null;
    /** Why the trainee was archived (the manager's request reason). */
    archive_reason: string | null;
};

export type ArchiveRequestStatus = 'pending' | 'approved' | 'rejected';

export type TraineeArchiveRequestSummary = {
    id: number;
    status: ArchiveRequestStatus;
    reason: string;
    review_note: string | null;
    requested_by: { id: number; name: string } | null;
    reviewed_by: { id: number; name: string } | null;
    created_at: string;
    reviewed_at: string | null;
};

export type ArchiveRequestRow = TraineeArchiveRequestSummary & {
    trainee: { id: number; name: string; position: string | null };
    store: StoreOption;
};

export type TraineeStatusCounts = {
    active: number;
    archived: number;
};

export type EvaluationState = {
    completed: boolean;
    rating: number | null;
    notes: string | null;
};

export type EvaluationItem = {
    id: number;
    category_id: number;
    parent_id: number | null;
    title: string;
    content: string | null;
    importance: Importance | null;
    requires_rating: boolean;
    counts_toward_progress: boolean;
    order: number;
    media: MediaItem[];
    children: EvaluationItem[];
    evaluation: EvaluationState | null;
};

export type ProgressCategory = {
    id: number;
    title: string;
    description: string | null;
    color: string | null;
    average_rating: number | null;
    items: EvaluationItem[];
};

export type QuizAttemptStatus = 'not_started' | 'in_progress' | 'completed';

/**
 * A section's quiz status as seen from the trainee page — deliberately
 * never carries a score or answers (see TraineeProgress::quizStatus). Safe
 * for any manager who can view this trainee, not just admins.
 */
export type SectionQuiz = {
    /** The live version's id — what "Send quiz" sends. */
    id: number;
    version: number;
    questions_count: number;
    /** The latest link was sent for an older version than the live one. */
    is_outdated: boolean;
    attempt: {
        status: QuizAttemptStatus;
        link: string | null;
        flagged: boolean;
        version: number;
    } | null;
};

export type ProgressSection = {
    id: number;
    title: string;
    description: string | null;
    icon: string | null;
    counts_toward_progress: boolean;
    pie_content_review: string | null;
    screen_to_shoulder: string | null;
    hands_on_shifts: string | null;
    average_rating: number | null;
    categories: ProgressCategory[];
    quiz: SectionQuiz | null;
};

export type TraineeProgressData = {
    sections: ProgressSection[];
    currentStepId: number | null;
    stats: TraineeStats;
};

export type RoleValue = 'super_admin' | 'manager';

export type RoleOption = { value: RoleValue; label: string };

/** Mirrors App\Enums\Permission — abilities a super admin can grant a manager. */
export type PermissionValue = 'share_quiz_links';

export type PermissionOption = {
    value: PermissionValue;
    label: string;
    description: string;
};

export type AdminUserRow = {
    id: number;
    name: string;
    email: string;
    role: RoleValue;
    /** Explicitly granted permissions. Always empty for super admins, who hold them all. */
    permissions: PermissionValue[];
    stores: StoreOption[];
    joined: string | null;
};

export type AdminStoreRow = {
    id: number;
    name: string;
    address: string | null;
    managers_count: number;
    trainees_count: number;
};

export type DashboardStats = {
    users: number;
    stores: number;
    trainees: number;
    sections: number;
    items: number;
};

export type ManagerStats = {
    trainees: number;
    completion: number;
    average_rating: number | null;
};

export type DevelopmentPickerItem = { id: number; title: string };

export type DevelopmentPickerCategory = {
    id: number;
    title: string;
    items: DevelopmentPickerItem[];
};

export type DevelopmentPickerSection = {
    id: number;
    title: string;
    categories: DevelopmentPickerCategory[];
};

export type DevelopmentStats = { completed: number; total: number };

export type DevelopmentPlanData = {
    sections: ProgressSection[];
    stats: DevelopmentStats;
};

export type DevelopmentStatus = 'pending' | 'active' | 'completed';

export const DEVELOPMENT_STATUS_LABELS: Record<DevelopmentStatus, string> = {
    pending: 'Pending',
    active: 'Active',
    completed: 'Completed',
};

export type DevelopmentCriterion = {
    id: number;
    label: string;
    description: string | null;
    order?: number;
    is_active?: boolean;
};

export type DevelopmentEvaluationRatingInput = {
    criterion_id: number;
    rating: number;
};

export type EvaluationGrade = 'A' | 'B' | 'C' | 'D';

export type DevelopmentEvaluationSummary = {
    id: number;
    evaluator: { id: number; name: string } | null;
    grade: EvaluationGrade | null;
    points: number | null;
    notes: string | null;
    submitted_at: string;
    ratings: { criterion: DevelopmentCriterion; rating: number }[];
} | null;

export type DevelopmentZoneTrainee = {
    id: number;
    name: string;
    position: string | null;
    store: StoreOption;
    status: DevelopmentStatus;
    /** Added straight into the zone — not on the Trainees roster. */
    development_only: boolean;
    stats: DevelopmentStats;
};

export type AddableTrainee = {
    id: number;
    name: string;
    position: string | null;
    store: StoreOption;
};

export type DevelopmentZoneShowData = {
    trainee: {
        id: number;
        name: string;
        position: string | null;
        store: StoreOption;
        status: DevelopmentStatus;
        development_only: boolean;
        hired_at: string | null;
        archived_at: string | null;
    };
    evaluation: DevelopmentEvaluationSummary;
    skillRatings: SkillRating[];
    assessmentHistory: AssessmentHistoryEntry[];
    developmentPlan: DevelopmentPlanData;
    developmentPicker: DevelopmentPickerSection[];
    canManagePlan: boolean;
    canComplete: boolean;
    canRemove: boolean;
    canReassess: boolean;
};

export type AssessmentAnswerType = 'yes_no' | 'level' | 'percentage';

/** A Development Zone assessment question. */
export type AssessmentQuestion = {
    id: number;
    prompt: string;
    answer_type: AssessmentAnswerType;
};

/** A station or skill and its questions, as answered in an assessment. */
export type AssessmentSkillForm = {
    id: number;
    name: string;
    description: string | null;
    questions: AssessmentQuestion[];
};

/** A station/skill as managed on the Assessment setup page. */
export type AssessmentSkillSetup = {
    id: number;
    name: string;
    description: string | null;
    /** Optional Content Builder station whose content is suggested. */
    section: { id: number; title: string } | null;
    is_active: boolean;
    questions: AssessmentQuestion[];
};

/** A station/skill rating from the latest assessment (0–5, ¼-star steps). */
export type SkillRating = {
    skill_id: number | null;
    name: string;
    /** Linked Content Builder station, if any (for plan suggestions). */
    section_id: number | null;
    stars: number;
    /** The original evaluation's rating, once the employee was reassessed. */
    baseline_stars: number | null;
    is_need: boolean;
};

export type AssessmentHistoryEntry = {
    id: number;
    is_reassessment: boolean;
    evaluator: { id: number; name: string } | null;
    notes: string | null;
    submitted_at: string;
    average_stars: number | null;
};

/** A row in the training-team-only Quiz Results list. */
export type QuizAttemptRow = {
    id: number;
    trainee: { id: number; name: string };
    store: StoreOption;
    section: { id: number; title: string };
    version: number;
    status: QuizAttemptStatus;
    flagged: boolean;
    score: number | null;
    /** The shareable link — only while the attempt is still open. */
    link: string | null;
    sent_at: string;
    started_at: string | null;
    completed_at: string | null;
};

/** One question's full breakdown for the Quiz Results detail page. */
export type QuizResultOption = {
    id: number;
    text: string;
    is_correct: boolean;
    is_chosen: boolean;
};

export type QuizResultQuestion = {
    id: number;
    prompt: string;
    type: QuizQuestionType;
    explanation: string | null;
    /** Chosen set exactly matches the correct set (same rule as the score). */
    is_correct: boolean;
    options: QuizResultOption[];
};

/** What a trainee sees about their own attempt once they've submitted. */
export type TraineeQuizResult = {
    score: number;
    correct_count: number;
    questions_count: number;
    questions: QuizResultQuestion[];
};

export type QuizResultDetail = {
    id: number;
    trainee: { id: number; name: string };
    store: StoreOption;
    section: { id: number; title: string };
    version: number;
    status: QuizAttemptStatus;
    flagged: boolean;
    score: number | null;
    correct_count: number | null;
    questions_count: number;
    link: string | null;
    sent_at: string;
    started_at: string | null;
    completed_at: string | null;
    /** The trainee confirmed they reviewed their results (link closed). */
    results_reviewed_at: string | null;
};
