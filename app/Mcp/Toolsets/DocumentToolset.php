<?php

namespace App\Mcp\Toolsets;

use App\Mcp\Toolset;
use App\Models\ClientFile;
use App\Services\ClientDocuments;
use Illuminate\Support\Facades\URL;

/**
 * Filing documents against a client — bank statements, ledgers, salary
 * certificates sent on WhatsApp, notices and replies, orders.
 *
 * A file reaches the app one of three ways:
 *  - content_base64: Claude has the bytes (a file it made, a small attachment);
 *  - source_url:     a public https download link;
 *  - create_document_upload_link: a one-off page the user (or the client) opens
 *    on their phone to upload straight from WhatsApp. Best for photos and PDFs
 *    shared in a chat, which Claude cannot pass on itself.
 */
class DocumentToolset extends Toolset
{
    private const LINKS = ['fbr_notice', 'proceeding', 'process', 'task', 'st_return', 'it_return'];

    public function __construct(private ClientDocuments $documents)
    {
    }

    public function tools(): array
    {
        $client = ['type' => 'string', 'description' => 'Client id or exact name.'];
        $meta = [
            'type'      => ['type' => 'string', 'enum' => ClientDocuments::TYPES, 'description' => 'Default other.'],
            'tax_year'  => ['type' => 'string', 'description' => 'e.g. 2026.'],
            'period'    => ['type' => 'string', 'description' => 'YYYY-MM, for monthly documents.'],
            'note'      => ['type' => 'string'],
            'link_type' => ['type' => 'string', 'enum' => self::LINKS, 'description' => 'Attach to a notice, proceeding, process, task or return row.'],
            'link_id'   => ['type' => 'integer'],
        ];

        return [
            'upload_client_document' => [
                'description' => 'File a document against a client: into their SharePoint folder (sub-folder by tax year or period) when they have one, otherwise kept on the server. Give the file as content_base64 or a public https source_url. For files the user has on WhatsApp, use create_document_upload_link instead. Max 25 MB.',
                'properties'  => [
                    'client'         => $client,
                    'file_name'      => ['type' => 'string', 'description' => 'Name with extension, e.g. "Meezan Jul-Dec 2025.pdf".'],
                    'content_base64' => ['type' => 'string'],
                    'source_url'     => ['type' => 'string'],
                ] + $meta,
                'required'    => ['client'],
                'handler'     => fn($a) => $this->upload($a),
            ],
            'create_document_upload_link' => [
                'description' => 'Make a one-off upload page for a client (valid 3 days by default) that the user or the client can open on a phone and drop files into — e.g. bank statements from WhatsApp. Files are filed with the type, year, period and link given here.',
                'properties'  => ['client' => $client, 'valid_days' => ['type' => 'integer', 'description' => '1–14, default 3.']] + $meta,
                'required'    => ['client'],
                'handler'     => fn($a) => $this->uploadLink($a),
            ],
            'list_client_documents' => [
                'description' => 'Documents filed against a client, newest first. Filter by type, tax year, period, or what they are attached to. Paged.',
                'properties'  => ['client' => $client] + array_diff_key($meta, ['note' => 1]) + $this->paging(),
                'required'    => ['client'],
                'handler'     => fn($a) => $this->listDocs($a),
            ],
            'get_document' => [
                'description' => 'One document\'s details and an open/download link (SharePoint link, or a signed link valid 24 hours).',
                'properties'  => ['id' => ['type' => 'integer']],
                'required'    => ['id'],
                'handler'     => fn($a) => $this->state($this->doc($a), true),
            ],
            'update_document' => [
                'description' => 'Change a document\'s type, tax year, period, note or attachment. The file itself is not changed.',
                'properties'  => ['id' => ['type' => 'integer']] + $meta,
                'required'    => ['id'],
                'handler'     => fn($a) => $this->update($a),
            ],
            'preview_delete_document' => [
                'description' => 'Show the document that would be deleted (from SharePoint or the server) and return a token. Nothing is deleted yet.',
                'properties'  => ['id' => ['type' => 'integer']],
                'required'    => ['id'],
                'handler'     => fn($a) => ['will_delete' => $this->state($d = $this->doc($a)), 'token' => $this->stage('doc_delete', ['id' => $d->id]), 'next_step' => 'Confirm with the user, then call confirm_delete_document.'],
            ],
            'confirm_delete_document' => [
                'description' => 'Delete the document shown by preview_delete_document, file included. Needs its token; only after the user agreed.',
                'properties'  => ['token' => ['type' => 'string']],
                'required'    => ['token'],
                'handler'     => fn($a) => $this->confirmDelete($a),
            ],
        ];
    }

    private function upload(array $args): array
    {
        $client = $this->client($args['client'] ?? '');
        $meta = $this->meta($args, $client->id);
        $name = $this->str($args, 'file_name');

        if ($b64 = $this->str($args, 'content_base64')) {
            $contents = base64_decode(preg_replace('/^data:[^,]+,/', '', $b64), true);
            if ($contents === false) {
                $this->fail('content_base64 is not valid base64.');
            }
            $name ?: $this->fail('file_name is required with content_base64.');
        } elseif ($url = $this->str($args, 'source_url')) {
            [$contents, $fetchedName] = $this->documents->fetch($url);
            $name = $name ?: $fetchedName;
        } else {
            $this->fail('Give content_base64 or source_url — or use create_document_upload_link for files on the user\'s phone.');
        }

        $file = $this->documents->store($client, $name, $contents, $meta + ['via' => 'claude']);

        return ['filed' => true, 'document' => $this->state($file, true)];
    }

    private function uploadLink(array $args): array
    {
        $client = $this->client($args['client'] ?? '');
        $meta = $this->meta($args, $client->id);
        $days = max(1, min(14, (int) ($args['valid_days'] ?? 3)));

        $url = URL::temporarySignedRoute('client-documents.upload', now()->addDays($days), array_filter([
            'client'    => $client->id,
            'type'      => $meta['category'],
            'tax_year'  => $meta['tax_year'],
            'period'    => $meta['period'],
            'note'      => $meta['notes'],
            'link_type' => $meta['link_type'],
            'link_id'   => $meta['link_id'],
        ], fn($v) => $v !== null && $v !== ''));

        return [
            'client'     => $this->clientSummary($client),
            'upload_url' => $url,
            'expires'    => now()->addDays($days)->toDateTimeString(),
            'files_go_to' => $client->folder_link ? 'The client\'s SharePoint folder' : 'The server (the client has no SharePoint folder linked)',
            'tip'        => 'Anyone with this link can upload to this client until it expires, so share it only with the user or the client.',
        ];
    }

    private function listDocs(array $args): array
    {
        $client = $this->client($args['client'] ?? '');
        $q = ClientFile::where('client_id', $client->id);

        if ($t = $this->oneOf($this->str($args, 'type'), ClientDocuments::TYPES, 'type')) {
            $q->where('category', $t);
        }
        if ($y = $this->str($args, 'tax_year')) {
            $q->where('tax_year', $y);
        }
        if ($p = $this->str($args, 'period')) {
            $q->where('period', $p);
        }
        if ($lt = $this->oneOf($this->str($args, 'link_type'), self::LINKS, 'link_type')) {
            $q->where('link_type', $lt);
            if (!empty($args['link_id'])) {
                $q->where('link_id', (int) $args['link_id']);
            }
        }

        return ['client' => $this->clientSummary($client)] + $this->page($q->latest(), $args, fn($f) => $this->state($f));
    }

    private function update(array $args): array
    {
        $doc = $this->doc($args);
        $changes = [];

        if ($t = $this->oneOf($this->str($args, 'type'), ClientDocuments::TYPES, 'type')) {
            $changes['category'] = $t;
        }
        foreach (['tax_year' => 'tax_year', 'period' => 'period', 'note' => 'notes'] as $arg => $col) {
            if (($v = $this->str($args, $arg)) !== null) {
                $changes[$col] = $v === '' ? null : $v;
            }
        }
        if (isset($changes['period']) && !preg_match('/^\d{4}-\d{2}$/', $changes['period'])) {
            $this->fail('period must be YYYY-MM.');
        }
        if (array_key_exists('link_type', $args)) {
            $link = $this->link($args, $doc->client_id);
            $changes['link_type'] = $link[0];
            $changes['link_id'] = $link[1];
        }
        if ($changes === []) {
            $this->fail('Nothing to change was given.');
        }

        $doc->update($changes);

        return ['updated' => array_keys($changes), 'document' => $this->state($doc->fresh(), true)];
    }

    private function confirmDelete(array $args): array
    {
        $staged = $this->unstage($args['token'] ?? null, 'doc_delete');
        $doc = ClientFile::find($staged['id']) ?? $this->fail('That document no longer exists.');
        $shown = $this->state($doc);

        $this->documents->delete($doc);

        return ['deleted' => true, 'document' => $shown];
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function meta(array $args, int $clientId): array
    {
        $period = $this->str($args, 'period');
        if ($period && !preg_match('/^\d{4}-\d{2}$/', $period)) {
            $this->fail('period must be YYYY-MM.');
        }
        [$linkType, $linkId] = $this->link($args, $clientId);

        return [
            'category'  => $this->oneOf($this->str($args, 'type'), ClientDocuments::TYPES, 'type') ?? 'other',
            'tax_year'  => $this->str($args, 'tax_year') ?: null,
            'period'    => $period ?: null,
            'notes'     => $this->str($args, 'note') ?: null,
            'link_type' => $linkType,
            'link_id'   => $linkId,
        ];
    }

    /** A validated attachment target that belongs to the same client. */
    private function link(array $args, int $clientId): array
    {
        $type = $this->str($args, 'link_type');
        if ($type === null || $type === '') {
            return [null, null];
        }

        $type = $this->oneOf($type, self::LINKS, 'link_type');
        $id = (int) ($args['link_id'] ?? 0) ?: $this->fail('link_id is required with link_type.');

        $model = [
            'fbr_notice' => \App\Models\FbrNotice::class, 'proceeding' => \App\Models\Proceeding::class,
            'process' => \App\Models\Process::class, 'task' => \App\Models\Task::class,
            'st_return' => \App\Models\StReturnTracker::class, 'it_return' => \App\Models\ItReturnTracker::class,
        ][$type];
        $record = $model::find($id) ?? $this->fail("No {$type} with id {$id}.");

        if ($record->client_id && (int) $record->client_id !== $clientId) {
            $this->fail("That {$type} belongs to a different client.");
        }

        return [$type, $id];
    }

    private function doc(array $args): ClientFile
    {
        return ClientFile::with('client:id,name')->find((int) ($args['id'] ?? 0)) ?? $this->fail('No document with that id.');
    }

    private function state(ClientFile $f, bool $withLink = false): array
    {
        $out = [
            'id'       => $f->id,
            'client'   => $this->clientSummary($f->client),
            'name'     => $f->original_name,
            'type'     => $f->category,
            'tax_year' => $f->tax_year,
            'period'   => $f->period,
            'note'     => $f->notes,
            'attached_to' => $f->link_type ? ['type' => $f->link_type, 'id' => $f->link_id] : null,
            'size'     => $f->sizeFormatted(),
            'stored'   => $f->storage === 'sharepoint' ? 'SharePoint: ' . $f->filename : 'server',
            'added'    => $f->created_at?->toDateTimeString(),
            'via'      => $f->via,
        ];

        return $withLink ? $out + ['link' => $this->documents->link($f)] : $out;
    }
}
