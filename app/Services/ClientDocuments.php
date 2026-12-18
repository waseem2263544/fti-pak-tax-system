<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientFile;
use App\Services\Microsoft\SharePointClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Filing documents against a client.
 *
 * Where the client has a SharePoint folder (clients.folder_link) and Microsoft
 * is connected, the file goes into that folder, under a sub-folder for the tax
 * year or period, so it sits with everything else the firm keeps for them.
 * Otherwise it is kept on the server. Either way client_files indexes it, so
 * it can be listed by type, year and period without searching SharePoint.
 */
class ClientDocuments
{
    public const MAX_BYTES = 25 * 1024 * 1024;

    public const TYPES = [
        'bank_statement', 'ledger', 'salary_certificate', 'invoice', 'sales_register',
        'purchase_register', 'fbr_notice', 'notice_reply', 'order', 'return', 'challan',
        'cnic', 'ntn_certificate', 'agreement', 'financial_statements', 'correspondence', 'other',
    ];

    public function __construct(private SharePointClient $sharepoint)
    {
    }

    /** @param array{category?:string,tax_year?:string,period?:string,notes?:string,link_type?:string,link_id?:int,mime_type?:string,via?:string,uploaded_by?:int} $meta */
    public function store(Client $client, string $name, string $contents, array $meta): ClientFile
    {
        $name = $this->cleanName($name);
        $size = strlen($contents);

        if ($size === 0) {
            throw new \RuntimeException('The file is empty.', -32602);
        }
        if ($size > self::MAX_BYTES) {
            throw new \RuntimeException('The file is larger than 25 MB.', -32602);
        }

        $mime = $meta['mime_type'] ?? ((new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: 'application/octet-stream');
        $base = [
            'client_id'     => $client->id,
            'uploaded_by'   => $meta['uploaded_by'] ?? auth()->id(),
            'original_name' => $name,
            'mime_type'     => $mime,
            'size'          => $size,
            'category'      => $meta['category'] ?? 'other',
            'notes'         => $meta['notes'] ?? null,
            'tax_year'      => $meta['tax_year'] ?? null,
            'period'        => $meta['period'] ?? null,
            'link_type'     => $meta['link_type'] ?? null,
            'link_id'       => $meta['link_id'] ?? null,
            'via'           => $meta['via'] ?? 'app',
        ];

        if ($folderId = $this->clientFolderId($client)) {
            $sub = $meta['tax_year'] ? "Tax Year {$meta['tax_year']}" : ($meta['period'] ?: 'Documents');
            $target = $this->sharepoint->ensureFolder($folderId, $sub);
            $item = $this->sharepoint->uploadLarge($target['id'], $name, $contents);

            return ClientFile::create($base + [
                'storage'  => 'sharepoint',
                'filename' => $sub . '/' . ($item['name'] ?? $name),
                'item_id'  => $item['id'] ?? null,
                'web_url'  => $item['webUrl'] ?? null,
            ]);
        }

        $relative = 'client-documents/' . $client->id . '/' . Str::uuid() . '-' . $name;
        $path = storage_path('app/' . $relative);
        @mkdir(dirname($path), 0755, true);

        if (file_put_contents($path, $contents) === false) {
            throw new \RuntimeException('Could not save the file on the server.');
        }

        return ClientFile::create($base + ['storage' => 'local', 'filename' => $relative]);
    }

    /** A link a signed-in team member can open. */
    public function link(ClientFile $file): ?string
    {
        if ($file->storage === 'sharepoint') {
            return $file->web_url;
        }

        return URL::temporarySignedRoute('client-documents.download', now()->addDay(), ['clientFile' => $file->id]);
    }

    public function delete(ClientFile $file): void
    {
        if ($file->storage === 'sharepoint' && $file->item_id) {
            try {
                $this->sharepoint->delete($file->item_id);
            } catch (\Throwable $e) {
                // Already gone from SharePoint is fine; anything else is not.
                if (!str_contains($e->getMessage(), '404')) {
                    throw $e;
                }
            }
        } elseif ($file->storage === 'local') {
            @unlink(storage_path('app/' . $file->filename));
        }

        $file->delete();
    }

    public function localPath(ClientFile $file): ?string
    {
        $path = storage_path('app/' . $file->filename);

        return $file->storage === 'local' && is_file($path) ? $path : null;
    }

    /**
     * Fetch a file from a public https link (e.g. a shared WhatsApp or Drive
     * download link). Internal addresses are refused at every redirect, so the
     * connector cannot be used to reach the server's own network.
     *
     * @return array{0: string, 1: string} [contents, file name]
     */
    public function fetch(string $url): array
    {
        $this->assertPublic($url);

        $response = Http::timeout(60)
            ->withOptions([
                'allow_redirects' => [
                    'max'         => 5,
                    'protocols'   => ['https'],
                    'on_redirect' => fn($req, $res, $uri) => $this->assertPublic((string) $uri),
                ],
                // Refuse oversized files before downloading them.
                'on_headers' => function ($res) {
                    if ((int) $res->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                        throw new \RuntimeException('The file at that link is larger than 25 MB.', -32602);
                    }
                },
            ])
            ->get($url);

        if (!$response->successful()) {
            throw new \RuntimeException("The link answered {$response->status()}; it may need a sign-in. Ask the user to upload through create_document_upload_link instead.", -32602);
        }

        $body = $response->body();
        if (strlen($body) > self::MAX_BYTES) {
            throw new \RuntimeException('The file at that link is larger than 25 MB.', -32602);
        }

        $name = null;
        if (preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', (string) $response->header('Content-Disposition'), $m)) {
            $name = rawurldecode($m[1]);
        }

        return [$body, $name ?: basename(parse_url($url, PHP_URL_PATH) ?: 'document')];
    }

    private function assertPublic(string $url): void
    {
        $parts = parse_url($url);

        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            throw new \RuntimeException('Only https links can be fetched.', -32602);
        }

        $ips = gethostbynamel($parts['host']) ?: [];
        if ($ips === []) {
            throw new \RuntimeException("Could not resolve {$parts['host']}.", -32602);
        }

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new \RuntimeException('That link points to a private address and was refused.', -32602);
            }
        }
    }

    /** The drive item id of the client's SharePoint folder, if there is one we can reach. */
    private function clientFolderId(Client $client): ?string
    {
        $path = self::folderPath((string) $client->folder_link);

        if ($path === null || !$this->sharepoint->connected()) {
            return null;
        }

        try {
            $item = $this->sharepoint->itemByPath($path);

            return isset($item['folder']) ? $item['id'] : null;
        } catch (\Throwable $e) {
            Log::warning('Client SharePoint folder not reachable', ['client' => $client->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * The library-relative path in a stored folder link. Links are kept as a
     * full browser URL (often with the real path in ?id=) or as a server path
     * like /sites/X/Shared Documents/Clients/ABC.
     */
    public static function folderPath(string $link): ?string
    {
        $link = trim($link);
        if ($link === '') {
            return null;
        }

        $query = parse_url($link, PHP_URL_QUERY);
        if ($query) {
            parse_str($query, $q);
            if (!empty($q['id'])) {
                $link = $q['id'];
            }
        }

        $link = rawurldecode($link);
        $pos = stripos($link, 'Shared Documents/');

        return $pos === false ? null : trim(substr($link, $pos + strlen('Shared Documents/')), '/');
    }

    private function cleanName(string $name): string
    {
        $name = trim(preg_replace('/[\\\\\/:*?"<>|#%\x00-\x1F]+/', ' ', $name));

        return mb_substr($name !== '' ? $name : 'document', 0, 180);
    }
}
