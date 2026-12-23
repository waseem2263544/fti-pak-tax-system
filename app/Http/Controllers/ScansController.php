<?php

namespace App\Http\Controllers;

use App\Services\Microsoft\SharePointClient;
use Illuminate\Http\Request;

/**
 * The office printer's scans: the Documents screen, pointed at one folder.
 *
 * That folder is in a person's own OneDrive, so every id that arrives in a
 * request is checked to be inside it before anything is done with it.
 */
class ScansController extends DocumentController
{
    protected string $routes = 'scans.';

    public function __construct(private SharePointClient $library)
    {
        parent::__construct($library->forScans());
    }

    /** Every action comes through here, so none can skip the check. */
    public function callAction($method, $parameters)
    {
        $root = $this->sharepoint->rootFolder();

        foreach (['id', 'folder'] as $field) {
            $id = request()->input($field);

            if ($id === null || $id === '' || ($field === 'folder' && $id === $root)) {
                continue;
            }

            try {
                // As an item, the Scans folder itself is not to be renamed or deleted.
                $allowed = is_string($id) && $id !== $root && $this->sharepoint->isInsideRoot($id);
            } catch (\Throwable) {
                $allowed = false;
            }

            abort_unless($allowed, 404);
        }

        return $this->{$method}(...array_values($parameters));
    }

    /** File a scan in a client's folder. */
    public function move(Request $request)
    {
        return $this->file($request, true);
    }

    public function copy(Request $request)
    {
        return $this->file($request, false);
    }

    /**
     * Client folders are in SharePoint, a different drive, and Graph cannot
     * move between drives. So the file is copied across, and the original is
     * deleted only once the copy is safely there.
     */
    private function file(Request $request, bool $removeOriginal)
    {
        $validated = $request->validate([
            'id'     => 'required|string',
            'target' => 'required|string',
        ]);

        try {
            $item = $this->sharepoint->item($validated['id']);

            if (isset($item['folder'])) {
                return back()->with('error', 'Only files can be filed from Scans, not whole folders.');
            }

            $contents = $this->sharepoint->download($validated['id']);
            $saved = $this->library->uploadLarge($validated['target'], $item['name'], $contents);

            if (($saved['size'] ?? null) !== strlen($contents)) {
                return back()->with('error', 'The copy did not arrive complete, so the scan was left where it is.');
            }

            if ($removeOriginal) {
                $this->sharepoint->delete($validated['id']);
            }
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', ($removeOriginal ? 'Moved ' : 'Copied ') . $saved['name'] . '.');
    }
}
