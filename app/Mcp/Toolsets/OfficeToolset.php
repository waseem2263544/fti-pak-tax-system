<?php

namespace App\Mcp\Toolsets;

use App\Mcp\Toolset;
use App\Models\FileNumber;
use App\Models\LetterNumber;
use App\Models\Post;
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
                    'limit'    => ['type' => 'integer'],
                ],
                'required'    => ['register'],
                'handler'     => fn($a) => $this->searchRegister($a),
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
                    'limit'  => ['type' => 'integer'],
                ],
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

        $rows = $register === 'files'
            ? $q->orderByDesc('file_no')->limit($this->limit($args))->get()->map(fn($f) => [
                'file_no' => $f->file_no, 'party' => $f->party_name, 'client_id' => $f->client_id, 'description' => $f->description,
            ])
            : $q->orderByDesc('date')->orderByDesc('sequence_no')->limit($this->limit($args))->get()->map(fn($l) => [
                'reference' => $l->reference, 'date' => $l->date?->toDateString(), 'party' => $l->party_name,
                'client_id' => $l->client_id, 'description' => $l->description,
            ]);

        return ['register' => $register, 'rows' => $rows];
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

        return ['reference' => $letter->reference, 'date' => $letter->date?->toDateString(), 'party' => $letter->party_name, 'description' => $letter->description];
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

        return ['file_no' => $file->file_no, 'party' => $file->party_name, 'description' => $file->description];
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

        return [
            'posts' => $q->orderByDesc('updated_at')->limit($this->limit($args))->get()->map(fn($p) => [
                'id'                => $p->id,
                'title'             => $p->title,
                'slug'              => $p->slug,
                'region'            => $p->region,
                'status'            => $p->status,
                'category'          => $p->category,
                'published_on'      => $p->published_on?->toDateString(),
                'unpublished_edits' => $p->status === 'published' && $p->differsFromLive(),
            ]),
        ];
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

        return ['saved' => true, 'id' => $post->id, 'slug' => $post->slug, 'status' => 'draft', 'edit_url' => route('blog.edit', $post)];
    }
}
