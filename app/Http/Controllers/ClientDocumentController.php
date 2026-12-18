<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ClientFile;
use App\Services\ClientDocuments;
use Illuminate\Http\Request;

/**
 * Two signed, login-free entry points for client documents:
 *
 *  - download: a server-kept file, through a link that expires in a day.
 *  - upload:   a one-off page (link made by Claude via create_document_upload_link)
 *              where someone on their phone can drop the WhatsApp files to be
 *              filed against the client. The client, type and year come from
 *              the signed link, so the page cannot be pointed elsewhere.
 */
class ClientDocumentController extends Controller
{
    public function __construct(private ClientDocuments $documents)
    {
    }

    public function download(ClientFile $clientFile)
    {
        if ($clientFile->storage === 'sharepoint' && $clientFile->web_url) {
            return redirect()->away($clientFile->web_url);
        }

        $path = $this->documents->localPath($clientFile) ?? abort(404);

        return response()->download($path, $clientFile->original_name);
    }

    public function uploadForm(Request $request, Client $client)
    {
        return view('client-documents.upload', [
            'client' => $client,
            'type'   => $request->query('type'),
            'year'   => $request->query('tax_year'),
            'period' => $request->query('period'),
            'saved'  => session('saved', []),
        ]);
    }

    public function upload(Request $request, Client $client)
    {
        $request->validate([
            'files'   => 'required|array|min:1|max:20',
            'files.*' => 'file|max:' . (ClientDocuments::MAX_BYTES / 1024),
            'note'    => 'nullable|string|max:1000',
        ]);

        \App\Support\Activity::$via = 'upload_link';
        $saved = [];

        foreach ($request->file('files') as $file) {
            $this->documents->store($client, $file->getClientOriginalName(), file_get_contents($file->getRealPath()), [
                'category'  => in_array($request->query('type'), ClientDocuments::TYPES, true) ? $request->query('type') : 'other',
                'tax_year'  => $request->query('tax_year'),
                'period'    => $request->query('period'),
                'link_type' => $request->query('link_type'),
                'link_id'   => $request->query('link_id') ? (int) $request->query('link_id') : null,
                'notes'     => $request->input('note') ?: $request->query('note'),
                'mime_type' => $file->getMimeType(),
                'via'       => 'upload_link',
            ]);
            $saved[] = $file->getClientOriginalName();
        }

        return back()->with('saved', $saved);
    }
}
