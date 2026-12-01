<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Whilesmart\Agents\Contracts\HasAgentResource;
use Whilesmart\Agents\Resources\AgentResource;
use Whilesmart\Agents\Resources\ResourceField;
use Whilesmart\Conversations\Enums\MessageDirection;
use Whilesmart\Conversations\Models\Conversation;
use Whilesmart\Conversations\Traits\HasConversations;

class ImportSession extends Model implements HasAgentResource
{
    use \App\Traits\HasFinanceOwner;
    use HasConversations;

    protected $fillable = [
        'file_name',
        'file_type',
        'document_type',
        'processor',
        'status',
        'suggestions',
        'metadata',
    ];

    protected $appends = ['conversation_id', 'revision'];

    protected $hidden = ['conversation'];

    protected $casts = [
        'suggestions' => 'array',
        'metadata' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $session) {
            $suggestionsChanged = $session->isDirty('suggestions') && ($session->exists || $session->suggestions !== []);
            if ($suggestionsChanged) {
                $session->suggestions = array_map(function (array $row) {
                    $row['id'] ??= (string) Str::uuid();

                    return $row;
                }, $session->suggestions ?? []);
            }
            $bump = $suggestionsChanged || ($session->exists && $session->isDirty('status'));
            if ($bump || $session->isDirty('metadata')) {
                $original = json_decode((string) $session->getRawOriginal('metadata'), true)['revision'] ?? 0;
                $session->metadata = [...($session->metadata ?? []), 'revision' => $original + ($bump ? 1 : 0)];
            }
        });
    }

    public function ensureSuggestionIds(): void
    {
        DB::transaction(function () {
            $locked = self::whereKey($this->id)->lockForUpdate()->firstOrFail();
            if (collect($locked->suggestions)->contains(fn ($row) => empty($row['id']))) {
                $locked->suggestions = array_map(function ($row) {
                    $row['id'] ??= (string) Str::uuid();

                    return $row;
                }, $locked->suggestions);
                $locked->save();
            }
            $this->setRawAttributes($locked->getAttributes(), true);
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): MorphOne
    {
        return $this->morphOne(Conversation::class, 'conversable')->oldestOfMany();
    }

    public function getConversationIdAttribute(): ?int
    {
        return $this->conversation?->id;
    }

    public function getRevisionAttribute(): int
    {
        return (int) ($this->metadata['revision'] ?? 0);
    }

    /**
     * What the owner wrote about the file when uploading it: the first message of the import's conversation.
     */
    public function getNotesAttribute(): ?string
    {
        return $this->conversation?->messages()
            ->where('direction', MessageDirection::Inbound)
            ->orderBy('id')
            ->value('body');
    }

    public static function agentResource(): AgentResource
    {
        return new AgentResource(
            name: 'import_sessions',
            model: self::class,
            table: 'import_sessions',
            description: 'Document import analysis status.',
            labelColumn: 'file_name',
            ownerKey: 'owner_id',
            ownerParam: 'user_id',
            ownerConstants: ['owner_type' => User::class],
            readable: [
                ResourceField::key(),
                ResourceField::string('file_name', 'Document name'),
                ResourceField::string('file_type', 'File format'),
                ResourceField::string('document_type', 'Document classification'),
                ResourceField::string('status', 'Analysis status'),
                ResourceField::internal('owner_id'),
                ResourceField::internal('owner_type', 'string'),
            ],
        );
    }
}
