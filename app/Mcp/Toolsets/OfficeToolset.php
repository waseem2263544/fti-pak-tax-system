<?php

namespace App\Mcp\Toolsets;

use App\Mcp\Toolset;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\FbrNotice;
use App\Models\FileNumber;
use App\Models\LetterNumber;
use App\Models\Post;
use App\Models\Proceeding;
use App\Models\Process;
use App\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * The office registers (file numbers, outgoing letter references) and the blog.
 *
 * Blog posts can be drafted and edited, never published: publishing asks for a
 * password in the app and pushes to the public website, and that stays a human
 * decision. Editing a post that is already live changes its draft only — the
 * website keeps serving the live revision until someone publishes in the app.
 */
class OfficeToolset extends Toolset
{
    private const POST_FIELDS = [
        'title' => 300, 'excerpt' => 1000, 'content' => null, 'category' => 80,
        'hero_image' => 400, 'hero_image_alt' => 300, 'focus_keyphrase' => 200,
        'related_keyphrases' => 500, 'meta_title' => 300, 'meta_description' => 400,
    ];

    public function tools(): array
    {
        $client = ['type' => 'string', 'description' => 'Client id or name, if they are a client on the books.'];

        $postProps = [];
        foreach (self::POST_FIELDS as $f => $max) {
            $postProps[$f] = ['type' => 'string'] + ($f === 'content' ? ['description' => 'HTML body.'] : []);
        }

        return [
            'search_register' => [
                'description' => 'Search the file-number register or the outgoing letter register by client, name, description or reference.',
                'properties'  => [
                    'register' => ['type' => 'string', 'enum' => ['files', 'letters']],
                    'search'   => ['type' => 'string'],
                    'client'   => $client,
                    'voided'   => ['type' => 'string', 'enum' => ['exclude', 'include', 'only'], 'description' => 'Default include.'],
                ] + $this->paging(),
                'required'    => ['register'],
                'handler'     => fn($a) => $this->searchRegister($a),
            ],
            'next_numbers' => [
                'description' => 'The next letter reference and file number that would be issued, without issuing them.',
                'handler'     => fn() => [
                    'next_letter_reference' => 'FTI/' . str_pad(LetterNumber::nextSequence(), 3, '0', STR_PAD_LEFT) . '/' . now()->year,
                    'next_file_no'          => FileNumber::nextNumber(),
                    'note'                  => 'Not reserved: someone issuing a number in the app first takes it.',
                ],
            ],
            'void_letter_number' => [
                'description' => 'Void an issued letter reference (kept in the register, marked void with the reason, never reissued).',
                'properties'  => ['reference' => ['type' => 'string', 'description' => 'e.g. FTI/012/2026.'], 'reason' => ['type' => 'string']],
                'required'    => ['reference', 'reason'],
                'handler'     => fn($a) => $this->void($a, 'letters'),
            ],
            'void_file_number' => [
                'description' => 'Void an issued file number (kept in the register, marked void with the reason).',
                'properties'  => ['file_no' => ['type' => 'integer'], 'reason' => ['type' => 'string']],
                'required'    => ['file_no', 'reason'],
                'handler'     => fn($a) => $this->void($a, 'files'),
            ],
            'global_search' => [
                'description' => 'Search across clients, tasks, FBR notices, proceedings, processes, documents and the letter register at once. Returns the top matches of each kind with ids.',
                'properties'  => ['query' => ['type' => 'string'], 'per_kind' => ['type' => 'integer', 'description' => 'Default 8.']],
                'required'    => ['query'],
                'handler'     => fn($a) => $this->globalSearch($a),
            ],
            'activity_log' => [
                'description' => 'Who changed what and when — in the app or "via Claude". For one client, one record, one team member, or the whole office. Newest first, paged.',
                'properties'  => [
                    'client'       => $client,
                    'subject_type' => ['type' => 'string', 'description' => 'e.g. Task, Client, Proceeding, FbrNotice, StReturnTracker, WhtPurchase.'],
                    'subject_id'   => ['type' => 'integer'],
                    'user'         => ['type' => 'string', 'description' => 'Team member id, email or exact name.'],
                    'via'          => ['type' => 'string', 'enum' => ['app', 'claude', 'upload_link']],
                    'since'        => ['type' => 'string', 'description' => 'YYYY-MM-DD.'],
                ] + $this->paging(),
                'handler'     => fn($a) => $this->activityLog($a),
            ],
            'issue_letter_number' => [
                'description' => 'Take the next outgoing letter reference (FTI/###/YYYY) and record what it is for. Give a client, or client_name for someone not on the books.',
                'properties'  => [
                    'client'      => $client,
                    'client_name' => ['type' => 'string'],
                    'description' => ['type' => 'string', 'description' => 'What the letter is, e.g. "Reply to notice u/s 122(9) TY2024".'],
                    'date'        => ['type' => 'string', 'description' => 'Letter date. Default today.'],
                ],
                'required'    => ['description'],
                'handler'     => fn($a) => $this->issueLetter($a),
            ],
            'issue_file_number' => [
                'description' => 'Open the next file number for a client (or a named party not on the books).',
                'properties'  => [
                    'client'      => $client,
                    'client_name' => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                ],
                'handler'     => fn($a) => $this->issueFile($a),
            ],
            'list_posts' => [
                'description' => 'Blog posts for fairtaxint.com: id, title, region, status, publish date, and whether a live post has unpublished edits.',
                'properties'  => [
                    'region' => ['type' => 'string', 'enum' => array_keys(Post::REGIONS)],
                    'status' => ['type' => 'string', 'enum' => array_keys(Post::STATUSES)],
                    'search' => ['type' => 'string'],
                ] + $this->paging(),
                'handler'     => fn($a) => $this->listPosts($a),
            ],
            'get_post' => [
                'description' => 'One blog post with its full content and SEO fields.',
                'properties'  => ['id' => ['type' => 'integer']],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->getPost($a),
            ],
            'save_post_draft' => [
                'description' => 'Create a new blog post as a draft (omit id) or edit an existing one (give id). Never publishes — the user publishes in the app. Editing a live post leaves the website unchanged until then.',
                'properties'  => ['id' => ['type' => 'integer'], 'region' => ['type' => 'string', 'enum' => array_keys(Post::REGIONS), 'description' => 'Required for a new post.']] + $postProps,
                'handler'     => fn($a) => $this->savePost($a),
            ],
        ];
    }

    // ── registers ────────────────────────────────────────────────────────────

    private function searchRegister(array $args): array
    {
        $register = $this->oneOf($this->str($args, 'register'), ['files', 'letters'], 'register') ?? $this->fail('register is required.');
        $q = ($register === 'files' ? FileNumber::query() : LetterNumber::query())->with('client:id,name');

        if ($c = $this->optionalClient($args['client'] ?? null)) {
            $q->where('client_id', $c->id);
        }

        match ($this->str($args, 'voided') ?: 'include') {
            'exclude' => $q->whereNull('voided_at'),
            'only'    => $q->whereNotNull('voided_at'),
            'include' => null,
            default   => $this->fail('voided must be exclude, include or only.'),
        };

        if ($s = $this->str($args, 'search')) {
            $q->where(function ($w) use ($s, $register) {
                $w->where('client_name', 'like', "%{$s}%")
                  ->orWhere('description', 'like', "%{$s}%")
                  ->orWhereHas('client', fn($c) => $c->where('name', 'like', "%{$s}%"));
                $register === 'files'
                    ? (ctype_digit($s) ? $w->orWhere('file_no', (int) $s) : null)
                    : $w->orWhere('reference', 'like', "%{$s}%");
            });
        }

        return ['register' => $register] + ($register === 'files'
            ? $this->page($q->orderByDesc('file_no'), $args, fn($f) => $this->fileState($f))
            : $this->page($q->orderByDesc('date')->orderByDesc('sequence_no'), $args, fn($l) => $this->letterState($l)));
    }

    private function fileState(FileNumber $f): array
    {
        return [
            'id' => $f->id, 'file_no' => $f->file_no, 'party' => $f->party_name, 'client_id' => $f->client_id,
            'description' => $f->description, 'voided' => $f->voided_at?->toDateString(), 'void_reason' => $f->void_reason,
        ];
    }

    private function letterState(LetterNumber $l): array
    {
        return [
            'id' => $l->id, 'reference' => $l->reference, 'date' => $l->date?->toDateString(), 'party' => $l->party_name,
            'client_id' => $l->client_id, 'description' => $l->description,
            'voided' => $l->voided_at?->toDateString(), 'void_reason' => $l->void_reason,
        ];
    }

    private function void(array $args, string $register): array
    {
        $reason = $this->str($args, 'reason') ?: $this->fail('reason is required.');

        if ($register === 'letters') {
            $ref = $this->str($args, 'reference') ?: $this->fail('reference is required.');
            $rows = LetterNumber::where('reference', $ref)->get();
        } else {
            $no = (int) ($args['file_no'] ?? 0) ?: $this->fail('file_no is required.');
            $rows = FileNumber::where('file_no', $no)->get();
        }

        if ($rows->count() !== 1) {
            $this->fail($rows->isEmpty() ? 'Nothing in the register matches that.' : 'Several register entries match that; void it in the app.');
        }

        $row = $rows->first();
        if ($row->voided_at) {
            $this->fail('That number is already void (' . $row->void_reason . ').');
        }

        $row->update(['voided_at' => now(), 'void_reason' => mb_substr($reason, 0, 500)]);

        return ['voided' => true, 'entry' => $register === 'letters' ? $this->letterState($row->fresh()) : $this->fileState($row->fresh())];
    }

    private function issueLetter(array $args): array
    {
        [$clientId, $name] = $this->party($args);
        $description = $this->str($args, 'description') ?: $this->fail('description is required.');
        $date = $this->date($this->str($args, 'date'), 'letter date') ?? now()->toDateString();

        // Lock the year's sequence so two letters cannot take the same number.
        $letter = DB::transaction(function () use ($clientId, $name, $description, $date) {
            $year = now()->year;
            $seq = (LetterNumber::where('year', $year)->lockForUpdate()->max('sequence_no') ?? 0) + 1;

            return LetterNumber::create([
                'date'        => $date,
                'reference'   => 'FTI/' . str_pad($seq, 3, '0', STR_PAD_LEFT) . '/' . $year,
                'sequence_no' => $seq,
                'year'        => $year,
                'client_id'   => $clientId,
                'client_name' => $clientId ? null : $name,
                'description' => mb_substr($description, 0, 500),
            ]);
        });

        return ['issued' => true, 'letter' => $this->letterState($letter->fresh())];
    }

    private function issueFile(array $args): array
    {
        [$clientId, $name] = $this->party($args);

        $file = DB::transaction(fn() => FileNumber::create([
            'file_no'     => (FileNumber::lockForUpdate()->max('file_no') ?? 0) + 1,
            'client_id'   => $clientId,
            'client_name' => $clientId ? null : $name,
            'description' => ($d = $this->str($args, 'description')) ? mb_substr($d, 0, 500) : null,
        ]));

        return ['issued' => true, 'file' => $this->fileState($file->fresh())];
    }

    /** @return array{0: ?int, 1: ?string} */
    private function party(array $args): array
    {
        if ($c = $this->optionalClient($args['client'] ?? null)) {
            return [$c->id, null];
        }

        $name = $this->str($args, 'client_name');

        return $name ? [null, mb_substr($name, 0, 255)] : $this->fail('Give a client, or a client_name for someone not on the books.');
    }

    // ── blog ─────────────────────────────────────────────────────────────────

    private function listPosts(array $args): array
    {
        $q = Post::query();

        if ($r = $this->oneOf($this->str($args, 'region'), array_keys(Post::REGIONS), 'region')) {
            $q->where('region', $r);
        }
        if ($s = $this->oneOf($this->str($args, 'status'), array_keys(Post::STATUSES), 'status')) {
            $q->where('status', $s);
        }
        if ($s = $this->str($args, 'search')) {
            $q->where(fn($w) => $w->where('title', 'like', "%{$s}%")->orWhere('focus_keyphrase', 'like', "%{$s}%"));
        }

        return $this->page($q->orderByDesc('updated_at'), $args, fn($p) => [
                'id'                => $p->id,
                'title'             => $p->title,
                'slug'              => $p->slug,
                'region'            => $p->region,
                'status'            => $p->status,
                'category'          => $p->category,
                'published_on'      => $p->published_on?->toDateString(),
                'unpublished_edits' => $p->status === 'published' && $p->differsFromLive(),
            ]);
    }

    private function getPost(array $args): array
    {
        $p = Post::find((int) ($args['id'] ?? 0)) ?? $this->fail('No post with that id.');

        return $p->only(array_merge(['id', 'region', 'slug', 'status', 'canonical_url', 'noindex', 'seo_score', 'readability_score'], array_keys(self::POST_FIELDS))) + [
            'published_on'      => $p->published_on?->toDateString(),
            'unpublished_edits' => $p->status === 'published' && $p->differsFromLive(),
        ];
    }

    private function savePost(array $args): array
    {
        $data = [];

        foreach (self::POST_FIELDS as $f => $max) {
            if (($v = $this->str($args, $f)) !== null) {
                if ($max && mb_strlen($v) > $max) {
                    $this->fail("{$f} may be at most {$max} characters.");
                }
                $data[$f] = $v === '' ? null : $v;
            }
        }

        if (!empty($args['id'])) {
            $post = Post::find((int) $args['id']) ?? $this->fail('No post with that id.');

            if (array_key_exists('title', $data) && !$data['title']) {
                $this->fail('title cannot be blank.');
            }
            if ($data === []) {
                $this->fail('Nothing to change was given.');
            }

            // Status is never touched: a live post stays live on its last published revision.
            $post->update($data);

            return [
                'saved'   => true,
                'id'      => $post->id,
                'status'  => $post->status,
                'message' => $post->status === 'published'
                    ? 'Saved as unpublished edits. The website still shows the live version until the post is published in the app.'
                    : 'Draft saved. Publish it from the app when ready.',
                'post'     => $this->getPost(['id' => $post->id]),
                'edit_url' => route('blog.edit', $post),
            ];
        }

        $region = $this->oneOf($this->str($args, 'region'), array_keys(Post::REGIONS), 'region') ?? $this->fail('region (pk or ae) is required for a new post.');
        $title = $data['title'] ?? $this->fail('title is required.');

        $post = Post::create($data + [
            'region'    => $region,
            'slug'      => Post::uniqueSlug($title, $region),
            'status'    => 'draft',
            'author_id' => $this->actor()->id,
        ]);

        if (!$post->read_time) {
            $post->update(['read_time' => $post->estimateReadTime()]);
        }

        return ['saved' => true, 'post' => $this->getPost(['id' => $post->id]), 'edit_url' => route('blog.edit', $post)];
    }

    // ── search and log ───────────────────────────────────────────────────────

    private function globalSearch(array $args): array
    {
        $q = $this->str($args, 'query') ?: $this->fail('query is required.');
        if (mb_strlen($q) < 2) {
            $this->fail('Search for at least 2 characters.');
        }
        $n = max(1, min(25, (int) ($args['per_kind'] ?? 8)));
        $like = "%{$q}%";
        $digits = preg_replace('/[^0-9]/', '', $q);

        return [
            'query'   => $q,
            'clients' => Client::where(function ($w) use ($like, $digits) {
                $w->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('contact_no', 'like', $like);
                if (strlen($digits) >= 4) {
                    foreach (['ntn', 'strn', 'cnic'] as $f) {
                        $w->orWhereRaw("REPLACE({$f}, '-', '') LIKE ?", ["%{$digits}%"]);
                    }
                }
            })->orderByDesc('is_active')->orderBy('name')->limit($n)->get()
                ->map(fn($c) => ['id' => $c->id, 'name' => $c->name, 'type' => $c->status, 'active' => (bool) $c->is_active]),
            'tasks' => Task::with('client:id,name')->where(fn($w) => $w->where('title', 'like', $like)->orWhere('description', 'like', $like))
                ->latest()->limit($n)->get()
                ->map(fn($t) => ['id' => $t->id, 'title' => $t->title, 'status' => $t->status, 'client' => $t->client?->name, 'due_date' => $t->due_date?->toDateString()]),
            'fbr_notices' => FbrNotice::with('client:id,name')->where(fn($w) => $w->where('subject', 'like', $like)->orWhere('notice_section', 'like', $like)->orWhere('body', 'like', $like))
                ->latest('email_received_at')->limit($n)->get()
                ->map(fn($x) => ['id' => $x->id, 'section' => $x->notice_section, 'tax_year' => $x->tax_year, 'status' => $x->status, 'client' => $x->client?->name]),
            'proceedings' => Proceeding::with('client:id,name')->where(fn($w) => $w->where('title', 'like', $like)->orWhere('case_number', 'like', $like)->orWhere('section', 'like', $like))
                ->latest()->limit($n)->get()
                ->map(fn($p) => ['id' => $p->id, 'title' => $p->title, 'stage' => $p->stage, 'status' => $p->status, 'client' => $p->client?->name]),
            'processes' => Process::with('client:id,name')->where('title', 'like', $like)->latest()->limit($n)->get()
                ->map(fn($p) => ['id' => $p->id, 'title' => $p->title, 'stage' => $p->stage, 'client' => $p->client?->name]),
            'documents' => ClientFile::with('client:id,name')->where(fn($w) => $w->where('original_name', 'like', $like)->orWhere('notes', 'like', $like))
                ->latest()->limit($n)->get()
                ->map(fn($f) => ['id' => $f->id, 'name' => $f->original_name, 'type' => $f->category, 'client' => $f->client?->name]),
            'letters' => LetterNumber::where(fn($w) => $w->where('reference', 'like', $like)->orWhere('description', 'like', $like)->orWhere('client_name', 'like', $like))
                ->orderByDesc('date')->limit($n)->get()
                ->map(fn($l) => ['reference' => $l->reference, 'date' => $l->date?->toDateString(), 'party' => $l->party_name, 'description' => $l->description]),
        ];
    }

    private function activityLog(array $args): array
    {
        $q = ActivityLog::with('user:id,name');

        if ($c = $this->optionalClient($args['client'] ?? null)) {
            $q->where('client_id', $c->id);
        }
        if ($t = $this->str($args, 'subject_type')) {
            $q->where('subject_type', $t);
            if (!empty($args['subject_id'])) {
                $q->where('subject_id', (int) $args['subject_id']);
            }
        }
        if ($u = $this->optionalUser($args['user'] ?? null)) {
            $q->where('user_id', $u->id);
        }
        if ($v = $this->oneOf($this->str($args, 'via'), ['app', 'claude', 'upload_link'], 'via')) {
            $q->where('via', $v);
        }
        if ($d = $this->date($this->str($args, 'since'))) {
            $q->where('created_at', '>=', $d);
        }

        return $this->page($q->orderByDesc('id'), $args, fn($l) => [
            'when'    => $l->created_at?->toDateTimeString(),
            'who'     => $l->user?->name ?? 'system',
            'via'     => $l->via === 'claude' ? 'via Claude' : $l->via,
            'action'  => $l->action,
            'record'  => $l->summary,
            'type'    => $l->subject_type,
            'id'      => $l->subject_id,
            'client_id' => $l->client_id,
            'changes' => $l->changes,
        ]);
    }
}
