<?php

namespace RSE\DynaFlow\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use RSE\DynaFlow\Concerns\HasRegisteredQueryScopes;
use RSE\DynaFlow\Database\Factories\DynaflowStepFactory;
use Spatie\Translatable\HasTranslations;

/**
 * @var string|null $name
 * @var string|null $description
 */
#[UseFactory(DynaflowStepFactory::class)]
class DynaflowStep extends Model
{
    use HasFactory;
    use HasRegisteredQueryScopes;
    use HasTranslations;

    /**
     * Stateful step types that require human interaction
     */
    public const STATEFUL_TYPES = ['approval', 'form', 'review', 'multi_choice'];

    /**
     * Stateless step types that auto-execute
     */
    public const STATELESS_TYPES = ['action', 'notification', 'http', 'script', 'decision', 'timer', 'delay', 'parallel', 'join', 'sub_workflow', 'conditional'];

    protected $fillable = [
        'dynaflow_id',
        'key',
        'type',
        'action_handler',
        'action_config',
        'name',
        'description',
        'order',
        'is_final',
        'auto_close',
        'active',
        'workflow_status',
        'completion_policy',
        'min_approvals',
        'metadata',
    ];

    protected $casts = [
        'is_final'      => 'boolean',
        'auto_close'    => 'boolean',
        'active'        => 'boolean',
        'min_approvals' => 'integer',
        'metadata'      => 'array',
        'action_config' => 'array',
    ];

    public array $translatable = ['name', 'description'];

    /**
     * With `dynaflow.step_types.strict` on, reject unknown types. Otherwise an
     * unknown type behaves like a human step (plugin types rely on that), and
     * a typo such as a stateless type the package doesn't know just waits forever.
     */
    protected static function booted(): void
    {
        static::saving(function (self $step): void {
            if (! config('dynaflow.step_types.strict', false) || $step->type === null) {
                return;
            }

            if (! in_array($step->type, [...static::statefulTypes(), ...static::statelessTypes()], true)) {
                throw new InvalidArgumentException("Unknown dynaflow step type [{$step->type}] on step [{$step->key}].");
            }
        });
    }

    /**
     * @return array<int, string>
     */
    public static function statefulTypes(): array
    {
        return [...self::STATEFUL_TYPES, ...config('dynaflow.step_types.stateful', [])];
    }

    /**
     * @return array<int, string>
     */
    public static function statelessTypes(): array
    {
        return [...self::STATELESS_TYPES, ...config('dynaflow.step_types.stateless', [])];
    }

    public function dynaflow(): BelongsTo
    {
        return $this->belongsTo(Dynaflow::class);
    }

    public function allowedTransitions(): BelongsToMany
    {
        return $this->belongsToMany(
            DynaflowStep::class,
            'dynaflow_step_transitions',
            'from_step_id',
            'to_step_id'
        )->withTimestamps();
    }

    public function assignees(): HasMany
    {
        return $this->hasMany(dynaflowStepAssigneeModel());
    }

    public function executions(): HasMany
    {
        return $this->hasMany(dynaflowStepExecutionModel());
    }

    public function canTransitionTo(DynaflowStep $step): bool
    {
        return $this->allowedTransitions()->where('to_step_id', $step->id)->exists();
    }

    /**
     * Get a metadata value by key
     */
    public function getMetadata(string $key, mixed $default = null): mixed
    {
        return data_get($this->metadata, $key, $default);
    }

    /**
     * Check if step should be auto-rejected after given hours
     */
    public function shouldAutoReject(int $hours): bool
    {
        $maxHours = $this->getMetadata('max_duration_to_reject');

        return $maxHours && $hours >= $maxHours;
    }

    /**
     * Check if step should be auto-accepted after given hours
     */
    public function shouldAutoAccept(int $hours): bool
    {
        $maxHours = $this->getMetadata('max_duration_to_accept');

        return $maxHours && $hours >= $maxHours;
    }

    /**
     * Get notification subject with placeholders replaced
     */
    public function getNotificationSubject(array $placeholders = []): string
    {
        $subject = $this->getMetadata('notification_subject', ['en' => '']);
        $translated = is_array($subject) ? ($subject[app()->getLocale()] ?? $subject['en'] ?? '') : $subject;

        return $this->replacePlaceholders($translated, $placeholders);
    }

    /**
     * Get notification message with placeholders replaced
     */
    public function getNotificationMessage(array $placeholders = []): string
    {
        $message = $this->getMetadata('notification_message', ['en' => '']);
        $translated = is_array($message) ? ($message[app()->getLocale()] ?? $message['en'] ?? '') : $message;

        return $this->replacePlaceholders($translated, $placeholders);
    }

    /**
     * Replace placeholders in a string
     */
    protected function replacePlaceholders(string $text, array $placeholders): string
    {
        foreach ($placeholders as $key => $value) {
            $text = str_replace('{' . $key . '}', $value, $text);
        }

        return $text;
    }

    /**
     * Check if this step type auto-executes (stateless)
     */
    public function isAutoExecutable(): bool
    {
        return in_array($this->type, static::statelessTypes(), true);
    }

    /**
     * Check if this step type requires human interaction (stateful)
     */
    public function isStateful(): bool
    {
        return in_array($this->type, static::statefulTypes(), true);
    }

    /**
     * Check if this step should be automatically skipped (active = false).
     * The engine will advance to the next allowed transition transparently.
     */
    public function isSkippable(): bool
    {
        return $this->active === false;
    }

    /**
     * Check if this step is a parallel fork gateway
     */
    public function isParallelFork(): bool
    {
        return $this->type === 'parallel';
    }

    /**
     * Check if this step is a join gateway
     */
    public function isJoin(): bool
    {
        return $this->type === 'join';
    }

    /**
     * Check if this step is a decision/conditional gateway
     */
    public function isDecision(): bool
    {
        return in_array($this->type, ['decision', 'conditional'], true);
    }

    /**
     * Get the action handler key for this step
     */
    public function getActionHandler(): ?string
    {
        return $this->action_handler ?? ($this->type === 'timer' ? 'delay' : $this->type);
    }

    /**
     * Get action configuration value by key
     */
    public function getActionConfig(string $key, mixed $default = null): mixed
    {
        return data_get($this->action_config, $key, $default);
    }

    /**
     * Get the entire action_config array. Prefer keyed access via
     * {@see getActionConfig()} when you only need one setting; use this when
     * an action handler needs the full map (e.g. `ParallelActionHandler` /
     * `JoinActionHandler` — the whole config is the handler's payload).
     *
     * @return array<string, mixed>
     */
    public function getActionConfigs(): array
    {
        return $this->action_config ?? [];
    }

    /**
     * Set action configuration
     */
    public function setActionConfig(array $config): self
    {
        $this->action_config = $config;

        return $this;
    }

    /**
     * Merge additional action configuration
     */
    public function mergeActionConfig(array $config): self
    {
        $this->action_config = array_merge($this->action_config ?? [], $config);

        return $this;
    }
}
