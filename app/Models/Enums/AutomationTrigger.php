<?php

declare(strict_types=1);

namespace App\Models\Enums;

use App\Models\AfterActionReport;
use App\Models\AssignmentRecord;
use App\Models\AwardRecord;
use App\Models\Calendar;
use App\Models\CombatRecord;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Message;
use App\Models\QualificationRecord;
use App\Models\RankRecord;
use App\Models\ServiceRecord;
use App\Models\Submission;
use App\Models\TrainingRecord;
use App\Models\TrainingRecordCredential;
use App\Models\User;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use ReflectionClass;

use function in_array;

enum AutomationTrigger: string implements HasLabel
{
    case AFTER_ACTION_REPORT_SUBMITTED = 'afteractionreport.submitted';
    case AFTER_ACTION_REPORT_REVIEWED = 'afteractionreport.reviewed';
    case ASSIGNMENT_RECORD_CREATED = 'assignmentrecord.created';
    case ASSIGNMENT_RECORD_UPDATED = 'assignmentrecord.updated';
    case ASSIGNMENT_RECORD_DELETED = 'assignmentrecord.deleted';
    case AWARD_RECORD_CREATED = 'awardrecord.created';
    case AWARD_RECORD_UPDATED = 'awardrecord.updated';
    case AWARD_RECORD_DELETED = 'awardrecord.deleted';
    case CALENDAR_CREATED = 'calendar.created';
    case CALENDAR_UPDATED = 'calendar.updated';
    case CALENDAR_DELETED = 'calendar.deleted';
    case COMBAT_RECORD_CREATED = 'combatrecord.created';
    case COMBAT_RECORD_UPDATED = 'combatrecord.updated';
    case COMBAT_RECORD_DELETED = 'combatrecord.deleted';
    case EVENT_CREATED = 'event.created';
    case EVENT_UPDATED = 'event.updated';
    case EVENT_DELETED = 'event.deleted';
    case EVENT_REGISTRATION_ATTENDED = 'eventregistration.attended';
    case EVENT_REGISTRATION_NO_SHOW = 'eventregistration.no_show';
    case MESSAGE_CREATED = 'message.created';
    case MESSAGE_UPDATED = 'message.updated';
    case MESSAGE_DELETED = 'message.deleted';
    case QUALIFICATION_RECORD_CREATED = 'qualificationrecord.created';
    case QUALIFICATION_RECORD_UPDATED = 'qualificationrecord.updated';
    case QUALIFICATION_RECORD_DELETED = 'qualificationrecord.deleted';
    case RANK_RECORD_CREATED = 'rankrecord.created';
    case RANK_RECORD_UPDATED = 'rankrecord.updated';
    case RANK_RECORD_DELETED = 'rankrecord.deleted';
    case SERVICE_RECORD_CREATED = 'servicerecord.created';
    case SERVICE_RECORD_UPDATED = 'servicerecord.updated';
    case SERVICE_RECORD_DELETED = 'servicerecord.deleted';
    case SUBMISSION_CREATED = 'submission.created';
    case SUBMISSION_UPDATED = 'submission.updated';
    case SUBMISSION_DELETED = 'submission.deleted';
    case TRAINING_RECORD_CREATED = 'trainingrecord.created';
    case TRAINING_RECORD_UPDATED = 'trainingrecord.updated';
    case TRAINING_RECORD_DELETED = 'trainingrecord.deleted';
    case USER_CREATED = 'user.created';
    case USER_UPDATED = 'user.updated';
    case USER_DELETED = 'user.deleted';
    case USER_ABSENT = 'user.absent';
    case USER_CONSECUTIVE_ABSENCES = 'user.consecutive_absences';
    case USER_DAILY_REVIEW = 'user.daily_review';
    case CREDENTIAL_EXPIRING = 'credential.expiring';
    case CREDENTIAL_EXPIRED = 'credential.expired';
    case QUALIFICATION_RECORD_EXPIRING = 'qualificationrecord.expiring';
    case QUALIFICATION_RECORD_EXPIRED = 'qualificationrecord.expired';

    /**
     * Get the trigger options grouped by model.
     *
     * @return array<string, array<string, string|null>>
     */
    public static function groupedOptions(): array
    {
        return [
            'User' => [
                self::USER_CREATED->value => self::USER_CREATED->getLabel(),
                self::USER_UPDATED->value => self::USER_UPDATED->getLabel(),
                self::USER_DELETED->value => self::USER_DELETED->getLabel(),
                self::USER_ABSENT->value => self::USER_ABSENT->getLabel(),
                self::USER_CONSECUTIVE_ABSENCES->value => self::USER_CONSECUTIVE_ABSENCES->getLabel(),
            ],
            'Assignment Record' => [
                self::ASSIGNMENT_RECORD_CREATED->value => self::ASSIGNMENT_RECORD_CREATED->getLabel(),
                self::ASSIGNMENT_RECORD_UPDATED->value => self::ASSIGNMENT_RECORD_UPDATED->getLabel(),
                self::ASSIGNMENT_RECORD_DELETED->value => self::ASSIGNMENT_RECORD_DELETED->getLabel(),
            ],
            'Award Record' => [
                self::AWARD_RECORD_CREATED->value => self::AWARD_RECORD_CREATED->getLabel(),
                self::AWARD_RECORD_UPDATED->value => self::AWARD_RECORD_UPDATED->getLabel(),
                self::AWARD_RECORD_DELETED->value => self::AWARD_RECORD_DELETED->getLabel(),
            ],
            'Combat Record' => [
                self::COMBAT_RECORD_CREATED->value => self::COMBAT_RECORD_CREATED->getLabel(),
                self::COMBAT_RECORD_UPDATED->value => self::COMBAT_RECORD_UPDATED->getLabel(),
                self::COMBAT_RECORD_DELETED->value => self::COMBAT_RECORD_DELETED->getLabel(),
            ],
            'Qualification Record' => [
                self::QUALIFICATION_RECORD_CREATED->value => self::QUALIFICATION_RECORD_CREATED->getLabel(),
                self::QUALIFICATION_RECORD_UPDATED->value => self::QUALIFICATION_RECORD_UPDATED->getLabel(),
                self::QUALIFICATION_RECORD_DELETED->value => self::QUALIFICATION_RECORD_DELETED->getLabel(),
            ],
            'Rank Record' => [
                self::RANK_RECORD_CREATED->value => self::RANK_RECORD_CREATED->getLabel(),
                self::RANK_RECORD_UPDATED->value => self::RANK_RECORD_UPDATED->getLabel(),
                self::RANK_RECORD_DELETED->value => self::RANK_RECORD_DELETED->getLabel(),
            ],
            'Service Record' => [
                self::SERVICE_RECORD_CREATED->value => self::SERVICE_RECORD_CREATED->getLabel(),
                self::SERVICE_RECORD_UPDATED->value => self::SERVICE_RECORD_UPDATED->getLabel(),
                self::SERVICE_RECORD_DELETED->value => self::SERVICE_RECORD_DELETED->getLabel(),
            ],
            'Training Record' => [
                self::TRAINING_RECORD_CREATED->value => self::TRAINING_RECORD_CREATED->getLabel(),
                self::TRAINING_RECORD_UPDATED->value => self::TRAINING_RECORD_UPDATED->getLabel(),
                self::TRAINING_RECORD_DELETED->value => self::TRAINING_RECORD_DELETED->getLabel(),
            ],
            'After-Action Report' => [
                self::AFTER_ACTION_REPORT_SUBMITTED->value => self::AFTER_ACTION_REPORT_SUBMITTED->getLabel(),
                self::AFTER_ACTION_REPORT_REVIEWED->value => self::AFTER_ACTION_REPORT_REVIEWED->getLabel(),
            ],
            'Calendar' => [
                self::CALENDAR_CREATED->value => self::CALENDAR_CREATED->getLabel(),
                self::CALENDAR_UPDATED->value => self::CALENDAR_UPDATED->getLabel(),
                self::CALENDAR_DELETED->value => self::CALENDAR_DELETED->getLabel(),
            ],
            'Event' => [
                self::EVENT_CREATED->value => self::EVENT_CREATED->getLabel(),
                self::EVENT_UPDATED->value => self::EVENT_UPDATED->getLabel(),
                self::EVENT_DELETED->value => self::EVENT_DELETED->getLabel(),
            ],
            'Event Registration' => [
                self::EVENT_REGISTRATION_ATTENDED->value => self::EVENT_REGISTRATION_ATTENDED->getLabel(),
                self::EVENT_REGISTRATION_NO_SHOW->value => self::EVENT_REGISTRATION_NO_SHOW->getLabel(),
            ],
            'Message' => [
                self::MESSAGE_CREATED->value => self::MESSAGE_CREATED->getLabel(),
                self::MESSAGE_UPDATED->value => self::MESSAGE_UPDATED->getLabel(),
                self::MESSAGE_DELETED->value => self::MESSAGE_DELETED->getLabel(),
            ],
            'Submission' => [
                self::SUBMISSION_CREATED->value => self::SUBMISSION_CREATED->getLabel(),
                self::SUBMISSION_UPDATED->value => self::SUBMISSION_UPDATED->getLabel(),
                self::SUBMISSION_DELETED->value => self::SUBMISSION_DELETED->getLabel(),
            ],
            'Scheduled' => [
                self::USER_DAILY_REVIEW->value => self::USER_DAILY_REVIEW->getLabel(),
                self::CREDENTIAL_EXPIRING->value => self::CREDENTIAL_EXPIRING->getLabel(),
                self::CREDENTIAL_EXPIRED->value => self::CREDENTIAL_EXPIRED->getLabel(),
                self::QUALIFICATION_RECORD_EXPIRING->value => self::QUALIFICATION_RECORD_EXPIRING->getLabel(),
                self::QUALIFICATION_RECORD_EXPIRED->value => self::QUALIFICATION_RECORD_EXPIRED->getLabel(),
            ],
        ];
    }

    public function getLabel(): ?string
    {
        return match ($this) {
            self::AFTER_ACTION_REPORT_SUBMITTED => 'After-Action Report Submitted',
            self::AFTER_ACTION_REPORT_REVIEWED => 'After-Action Report Reviewed',
            self::ASSIGNMENT_RECORD_CREATED => 'Assignment Record Created',
            self::ASSIGNMENT_RECORD_UPDATED => 'Assignment Record Updated',
            self::ASSIGNMENT_RECORD_DELETED => 'Assignment Record Deleted',
            self::AWARD_RECORD_CREATED => 'Award Record Created',
            self::AWARD_RECORD_UPDATED => 'Award Record Updated',
            self::AWARD_RECORD_DELETED => 'Award Record Deleted',
            self::CALENDAR_CREATED => 'Calendar Created',
            self::CALENDAR_UPDATED => 'Calendar Updated',
            self::CALENDAR_DELETED => 'Calendar Deleted',
            self::COMBAT_RECORD_CREATED => 'Combat Record Created',
            self::COMBAT_RECORD_UPDATED => 'Combat Record Updated',
            self::COMBAT_RECORD_DELETED => 'Combat Record Deleted',
            self::EVENT_CREATED => 'Event Created',
            self::EVENT_UPDATED => 'Event Updated',
            self::EVENT_DELETED => 'Event Deleted',
            self::EVENT_REGISTRATION_ATTENDED => 'Event Registration Attended',
            self::EVENT_REGISTRATION_NO_SHOW => 'Event Registration No Show',
            self::MESSAGE_CREATED => 'Message Created',
            self::MESSAGE_UPDATED => 'Message Updated',
            self::MESSAGE_DELETED => 'Message Deleted',
            self::QUALIFICATION_RECORD_CREATED => 'Qualification Record Created',
            self::QUALIFICATION_RECORD_UPDATED => 'Qualification Record Updated',
            self::QUALIFICATION_RECORD_DELETED => 'Qualification Record Deleted',
            self::RANK_RECORD_CREATED => 'Rank Record Created',
            self::RANK_RECORD_UPDATED => 'Rank Record Updated',
            self::RANK_RECORD_DELETED => 'Rank Record Deleted',
            self::SERVICE_RECORD_CREATED => 'Service Record Created',
            self::SERVICE_RECORD_UPDATED => 'Service Record Updated',
            self::SERVICE_RECORD_DELETED => 'Service Record Deleted',
            self::SUBMISSION_CREATED => 'Submission Created',
            self::SUBMISSION_UPDATED => 'Submission Updated',
            self::SUBMISSION_DELETED => 'Submission Deleted',
            self::TRAINING_RECORD_CREATED => 'Training Record Created',
            self::TRAINING_RECORD_UPDATED => 'Training Record Updated',
            self::TRAINING_RECORD_DELETED => 'Training Record Deleted',
            self::USER_CREATED => 'User Created',
            self::USER_UPDATED => 'User Updated',
            self::USER_DELETED => 'User Deleted',
            self::USER_ABSENT => 'Member Marked Absent',
            self::USER_CONSECUTIVE_ABSENCES => 'Consecutive Absences Reached',
            self::USER_DAILY_REVIEW => 'User Daily Review',
            self::CREDENTIAL_EXPIRING => 'Credential Expiring',
            self::CREDENTIAL_EXPIRED => 'Credential Expired',
            self::QUALIFICATION_RECORD_EXPIRING => 'Qualification Expiring',
            self::QUALIFICATION_RECORD_EXPIRED => 'Qualification Expired',
        };
    }

    public function getModelClass(): string
    {
        return match ($this) {
            self::AFTER_ACTION_REPORT_SUBMITTED,
            self::AFTER_ACTION_REPORT_REVIEWED => AfterActionReport::class,

            self::ASSIGNMENT_RECORD_CREATED,
            self::ASSIGNMENT_RECORD_UPDATED,
            self::ASSIGNMENT_RECORD_DELETED => AssignmentRecord::class,

            self::AWARD_RECORD_CREATED,
            self::AWARD_RECORD_UPDATED,
            self::AWARD_RECORD_DELETED => AwardRecord::class,

            self::CALENDAR_CREATED,
            self::CALENDAR_UPDATED,
            self::CALENDAR_DELETED => Calendar::class,

            self::COMBAT_RECORD_CREATED,
            self::COMBAT_RECORD_UPDATED,
            self::COMBAT_RECORD_DELETED => CombatRecord::class,

            self::EVENT_CREATED,
            self::EVENT_UPDATED,
            self::EVENT_DELETED => Event::class,

            self::EVENT_REGISTRATION_ATTENDED,
            self::EVENT_REGISTRATION_NO_SHOW => EventRegistration::class,

            self::MESSAGE_CREATED,
            self::MESSAGE_UPDATED,
            self::MESSAGE_DELETED => Message::class,

            self::QUALIFICATION_RECORD_CREATED,
            self::QUALIFICATION_RECORD_UPDATED,
            self::QUALIFICATION_RECORD_DELETED,
            self::QUALIFICATION_RECORD_EXPIRING,
            self::QUALIFICATION_RECORD_EXPIRED => QualificationRecord::class,

            self::CREDENTIAL_EXPIRING,
            self::CREDENTIAL_EXPIRED => TrainingRecordCredential::class,

            self::RANK_RECORD_CREATED,
            self::RANK_RECORD_UPDATED,
            self::RANK_RECORD_DELETED => RankRecord::class,

            self::SERVICE_RECORD_CREATED,
            self::SERVICE_RECORD_UPDATED,
            self::SERVICE_RECORD_DELETED => ServiceRecord::class,

            self::SUBMISSION_CREATED,
            self::SUBMISSION_UPDATED,
            self::SUBMISSION_DELETED => Submission::class,

            self::TRAINING_RECORD_CREATED,
            self::TRAINING_RECORD_UPDATED,
            self::TRAINING_RECORD_DELETED => TrainingRecord::class,

            self::USER_CREATED,
            self::USER_UPDATED,
            self::USER_DELETED,
            self::USER_ABSENT,
            self::USER_CONSECUTIVE_ABSENCES,
            self::USER_DAILY_REVIEW => User::class,
        };
    }

    public function isScheduled(): bool
    {
        return in_array($this, [
            self::USER_DAILY_REVIEW,
            self::CREDENTIAL_EXPIRING,
            self::CREDENTIAL_EXPIRED,
            self::QUALIFICATION_RECORD_EXPIRING,
            self::QUALIFICATION_RECORD_EXPIRED,
        ], true);
    }

    /**
     * The additional model keys a trigger provides beyond its model's own.
     *
     * @return array<string, mixed>
     */
    public function getScheduledContextExample(): array
    {
        return match ($this) {
            self::USER_DAILY_REVIEW => [
                'time_in_grade_days' => 45,
                'time_in_service_days' => 365,
                'days_since_last_seen' => 3,
                'events_attended_30d' => 4,
                'events_missed_30d' => 1,
                'qualification_ids' => [1, 2],
            ],
            self::CREDENTIAL_EXPIRING,
            self::CREDENTIAL_EXPIRED => [
                'user_id' => 1,
                'credential_id' => 1,
                'credential_name' => 'Example Credential',
                'days_until_expiry' => 14,
            ],
            self::QUALIFICATION_RECORD_EXPIRING,
            self::QUALIFICATION_RECORD_EXPIRED => [
                'qualification_name' => 'Example Qualification',
                'days_until_expiry' => 14,
            ],
            self::USER_ABSENT,
            self::USER_CONSECUTIVE_ABSENCES => [
                'after_action_report_id' => 1,
                'evolution_id' => 1,
                'evolution_name' => 'Example Evolution',
                'consecutive_absences' => 3,
            ],
            default => [],
        };
    }

    /**
     * Get an example of the context passed to the automation.
     *
     * @return array<string, mixed>
     */
    public function getExampleContext(): array
    {
        $modelClass = $this->getModelClass();
        $modelFields = [...$this->getModelFields($modelClass), ...$this->getScheduledContextExample()];
        ksort($modelFields);

        $causer = [
            'email' => 'john@example.com',
            'id' => 1,
            'name' => 'John Doe',
        ];

        return [
            'now' => Date::now(),
            'model' => $modelFields,
            'model_type' => $modelClass,
            'model_id' => $modelFields['id'] ?? null,
            'causer' => $causer,
            'causer_id' => $causer['id'],
            'changes' => null,
        ];
    }

    private function getModelFields(string $modelClass): array
    {
        $reflection = new ReflectionClass($modelClass);
        $docComment = $reflection->getDocComment();

        if ($docComment === false) {
            return ['id' => 1];
        }

        $fields = ['id' => 1];

        // Parse @property annotations from docblock
        preg_match_all('/@property(?:-read)?\s+([^\s]+)\s+\$(\w+)/', $docComment, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $type = $match[1];
            $name = $match[2];

            // Skip relationships and complex types
            if (Str::contains($type, 'Collection') || Str::contains($type, '|null')) {
                $type = Str::replace('|null', '', $type);
            }

            $fields[$name] = $this->getExampleValueForType($type, $name);
        }

        return $fields;
    }

    private function getExampleValueForType(string $type, string $name): mixed
    {
        if ($name === 'id' || Str::endsWith($name, '_id')) {
            return 1;
        }

        if (Str::contains($name, 'email')) {
            return 'user@example.com';
        }

        if (Str::contains($name, 'name')) {
            return 'Example Name';
        }

        if (Str::contains($name, ['date', '_at'])) {
            return '2026-01-14T12:00:00Z';
        }

        if (Str::contains($name, ['url', 'link'])) {
            return 'https://example.com';
        }

        return match ($type) {
            'int', 'integer' => 1,
            'float', 'double' => 1.0,
            'bool', 'boolean' => true,
            'string' => 'example',
            'array' => [],
            'Carbon', Carbon::class => '2026-01-14T12:00:00Z',
            default => 'value',
        };
    }
}
