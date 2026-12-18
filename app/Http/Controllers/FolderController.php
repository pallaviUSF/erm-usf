<?php

namespace App\Http\Controllers;

use App\Models\Folder;
use App\Models\FolderFile;
use App\Models\FolderSubfolder;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class FolderController extends Controller
{
    private const BLOCKED_EXTENSIONS = [
        'exe','bat','cmd','com','msi','vbs','vbe','jse','ws','wsf','wsc','wsh',
        'ps1','ps2','psc1','psc2','msh','msh1','msh2','inf','reg','scf','lnk','pif',
        'application','gadget','jar','jnlp','app','deb','rpm','dmg','pkg','run',
        'sh','bash','zsh','fish','csh','ksh','php','php3','php4','php5','php7','phtml',
        'php8','phar','asp','aspx','cshtml','vbhtml','jsp','cfm','pl','rb','lua',
        'tcl','cgi','htaccess','htpasswd',
        'dll','sys','drv','cpl','ocx','ax','acm',
        'hta','scr','sct','shb','shs','xbap','xnk',
        'action','workflow','command',
    ];

    private const BLOCKED_MIMES = [
        'application/x-php','application/php','text/x-php','application/x-executable',
        'application/x-msdownload','application/x-msdos-program',
        'application/x-sh','application/x-csh',
    ];

    private const PREVIEWABLE_MIMES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/bmp',
        'image/avif',
        'video/mp4',
        'video/webm',
        'audio/mpeg',
        'audio/ogg',
        'audio/wav',
        'text/plain',
        'text/csv',
    ];

    private function isAdmin(): bool
    {
        return strtolower((string) auth()->user()?->role) === 'admin';
    }

    private function authorizeFolder(Folder $folder): void
    {
        abort_unless($this->isAdmin() || (int) $folder->user_id === (int) auth()->id(), 403);
    }

    private function authorizeFile(FolderFile $file): void
    {
        $folder = $file->folder;
        abort_if(!$folder, 404);
        $this->authorizeFolder($folder);
        abort_unless($this->isAdmin() || (int) $file->user_id === (int) auth()->id(), 403);
    }

    private function resolvePublicFilePath(FolderFile $file): string
    {
        $disk = Storage::disk('public');
        if ($file->file_path && $disk->exists($file->file_path)) {
            return $file->file_path;
        }

        if ($file->url) {
            $urlPath = parse_url($file->url, PHP_URL_PATH);
            $filename = basename(is_string($urlPath) ? $urlPath : $file->url);
            $legacyPath = 'uploads/' . $filename;
            if ($disk->exists($legacyPath)) {
                return $legacyPath;
            }
        }

        abort(404, 'File not found on server.');
    }

    /**
     * API: Get dynamic folders and files map for a specific user
     */
    public function getUserFoldersAndFiles(Request $request, $userId)
    {
        $user = User::find($userId);
        if (!$user) {
            return response()->json([
                'status'  => 'error',
                'message' => 'User not found',
            ], 404);
        }
        abort_unless($this->isAdmin() || (int) $user->id === (int) $request->user()->id, 403);

        $folderSearch = trim((string) $request->input('folder_search', $request->input('search', '')));
        $folders = Folder::where('user_id', $user->id)
            ->when($folderSearch !== '', function ($query) use ($folderSearch) {
                $query->where(function ($matches) use ($folderSearch) {
                    $like = "%{$folderSearch}%";
                    $matches->where('name', 'like', $like)
                        ->orWhereHas('subfolders', fn ($subfolders) => $subfolders->where('name', 'like', $like))
                        ->orWhereHas('files', function ($files) use ($like) {
                            $files->where('name', 'like', $like)
                                ->orWhere('sub_folder', 'like', $like)
                                ->orWhere('type', 'like', $like)
                                ->orWhere('admin_note', 'like', $like);
                        });
                });
            })
            ->withCount('files')
            ->orderBy('name')
            ->paginate(min(max($request->integer('per_page', 20), 1), 100))
            ->withQueryString();

        $folderData = $folders->getCollection()
            ->map(fn($f) => [
                'id'        => $f->id,
                'name'      => $f->name,
                'fileCount' => $f->files_count,
            ]);

        $filesQuery = FolderFile::where('user_id', $user->id);
        $folderId = $request->integer('folder_id');
        if ($folderId > 0) {
            $filesQuery->where('folder_id', $folderId);
        } else {
            $filesQuery->whereRaw('1 = 0');
        }
        if ($request->filled('search')) {
            $search = $request->input('search');
            $filesQuery->where(function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('sub_folder', 'like', "%{$search}%")
                    ->orWhere('type', 'like', "%{$search}%")
                    ->when($this->isAdmin(), fn ($notes) => $notes->orWhere('admin_note', 'like', "%{$search}%"));
            });
        }
        if ($request->filled('sub_folder') && $request->input('sub_folder') !== 'all') {
            $filesQuery->where('sub_folder', $request->input('sub_folder'));
        }
        $files = $filesQuery->orderByDesc('created_at')
            ->paginate(min(max($request->integer('file_per_page', 20), 1), 100), ['*'], 'file_page')
            ->withQueryString();

        $folderIds = $folderData->pluck('id')->values()->toArray();
        $filesMap = array_fill(0, count($folderIds), []);

        foreach ($files->items() as $file) {

            $folderIndex = array_search($file->folder_id, $folderIds);

            if ($folderIndex === false) {
                continue;
            }

            $filesMap[$folderIndex][] = [
                'id'               => $file->id,
                'folder_id'        => $file->folder_id,
                'name'             => $file->name,
                'subFolder'        => $file->sub_folder,
                'sub_folder'       => $file->sub_folder,
                'uploadedBy'       => $file->uploaded_by ?: $user->name,
                'type'             => $file->type ?: 'doc',
                'size'             => $file->size ?: '512 KB',
                'uploadedAt'       => $file->uploaded_at ?: ($file->created_at ? $file->created_at->format('d/m/Y h:i A') : ''),
                'startDate'        => $file->start_date ?: '',
                'endDate'          => $file->end_date ?: '',
                'cancellationDate' => $file->cancellation_date ?: '',
                'adminNote'        => $this->isAdmin() ? ($file->admin_note ?: '') : '',
                'url'              => $file->id ? "/files/{$file->id}/view" : $file->url,
                'data'             => $file->data ?: ['title' => $file->name],
            ];
        }

        $fileSubFolders = FolderFile::where('user_id', $user->id)
            ->where('folder_id', $folderId > 0 ? $folderId : 0)
            ->whereNotNull('sub_folder')
            ->where('sub_folder', '!=', '')
            ->distinct()
            ->orderBy('sub_folder')
            ->limit(100)
            ->pluck('sub_folder')
            ->all();
        $savedSubFolders = FolderSubfolder::whereHas('folder', fn ($query) => $query->where('user_id', $user->id))
            ->where('folder_id', $folderId > 0 ? $folderId : 0)
            ->orderBy('name')
            ->limit(100)
            ->pluck('name')
            ->all();
        $existingSubFolders = collect($savedSubFolders)
            ->merge($fileSubFolders)
            ->unique()
            ->sort()
            ->values();
        $matchingFiles = collect();
        $matchingSubfolders = collect();
        if ($folderId === 0 && $folderSearch !== '') {
            $like = "%{$folderSearch}%";
            $matchingFiles = FolderFile::where('user_id', $user->id)
                ->where(function ($query) use ($like) {
                    $query->where('name', 'like', $like)
                        ->orWhere('sub_folder', 'like', $like)
                        ->orWhere('type', 'like', $like)
                        ->orWhere('admin_note', 'like', $like);
                })
                ->with('folder:id,name')
                ->orderByDesc('created_at')
                ->limit(100)
                ->get()
                ->map(fn (FolderFile $file) => [
                    'id' => $file->id,
                    'folder_id' => $file->folder_id,
                    'folderId' => $file->folder_id,
                    'folder_name' => $file->folder?->name,
                    'folderName' => $file->folder?->name,
                    'name' => $file->name,
                    'sub_folder' => $file->sub_folder,
                    'subFolder' => $file->sub_folder,
                    'uploadedBy' => $file->uploaded_by ?: $user->name,
                    'type' => $file->type ?: 'doc',
                    'size' => $file->size ?: '512 KB',
                    'uploadedAt' => $file->uploaded_at ?: ($file->created_at?->format('d/m/Y h:i A') ?? ''),
                    'adminNote' => $this->isAdmin() ? ($file->admin_note ?: '') : '',
                    'url' => $file->id ? "/files/{$file->id}/view" : $file->url,
                ])->values();
            $matchingSubfolders = FolderSubfolder::whereHas('folder', fn ($query) => $query->where('user_id', $user->id))
                ->where('name', 'like', $like)
                ->with('folder:id,name')
                ->orderBy('name')
                ->limit(100)
                ->get()
                ->map(fn (FolderSubfolder $subfolder) => [
                    'id' => $subfolder->id,
                    'folder_id' => $subfolder->folder_id,
                    'folder_name' => $subfolder->folder?->name,
                    'name' => $subfolder->name,
                ])->values();
        }

        return response()->json([
            'status'     => 'success',
            'folders'    => $folderData->values(),
            'foldersPagination' => [
                'current_page' => $folders->currentPage(),
                'last_page' => $folders->lastPage(),
                'per_page' => $folders->perPage(),
                'total' => $folders->total(),
                'from' => $folders->firstItem(),
                'to' => $folders->lastItem(),
            ],
            'filesMap'   => $filesMap,
            'filesPagination' => [
                'current_page' => $files->currentPage(),
                'last_page' => $files->lastPage(),
                'per_page' => $files->perPage(),
                'total' => $files->total(),
                'from' => $files->firstItem(),
                'to' => $files->lastItem(),
            ],
            'subFolders' => $existingSubFolders,
            'matchingFiles' => $matchingFiles,
            'matchingSubfolders' => $matchingSubfolders,
        ]);
    }

    public function getMyFoldersAndFiles(Request $request)
    {
        return $this->getUserFoldersAndFiles($request, $request->user()->id);
    }

    public function getAdminUserFoldersAndFiles(Request $request, $userId)
    {
        abort_unless($this->isAdmin(), 403);

        return $this->getUserFoldersAndFiles($request, $userId);
    }

    /**
     * API: Return all folders with their subfolders and files nested — single call for popup preview.
     */
    public function getAdminUserFolderTree(Request $request, $userId)
    {
        abort_unless($this->isAdmin(), 403);

        $user = User::findOrFail($userId);

        $folders = Folder::where('user_id', $user->id)
            ->with(['subfolders:id,folder_id,name'])
            ->withCount('files')
            ->orderBy('name')
            ->get();

        $disk = Storage::disk('public');
        $tree = $folders->map(function ($folder) use ($user, $disk) {
            // Get files for this folder
            $files = FolderFile::where('user_id', $user->id)
                ->where('folder_id', $folder->id)
                ->orderByDesc('created_at')
                ->limit(50)
                ->get()
                ->map(function ($file) use ($user, $disk) {
                    return [
                        'id'         => $file->id,
                        'name'       => $file->name,
                        'sub_folder' => $file->sub_folder,
                        'type'       => $file->type ?: 'doc',
                        'size'       => $file->size ?: '',
                        'uploadedBy' => $file->uploaded_by ?: $user->name,
                        'admin_note' => $file->admin_note ?: '',
                        'url'        => $file->id ? "/files/{$file->id}/view" : $file->url,
                    ];
                });

            return [
                'id'         => $folder->id,
                'name'       => $folder->name,
                'fileCount'  => $folder->files_count,
                'subfolders' => $folder->subfolders->map(fn ($s) => [
                    'id'   => $s->id,
                    'name' => $s->name,
                ])->values()->all(),
                'files'      => $files->values()->all(),
            ];
        });

        return response()->json([
            'status' => 'success',
            'data'   => $tree->values()->all(),
        ]);
    }

    public function indexMySubfolders(Request $request, $folderId)
    {
        $folder = Folder::where('user_id', $request->user()->id)->findOrFail($folderId);

        return $this->indexSubfolders($request, $folder->id);
    }

    public function indexAdminUserSubfolders(Request $request, $userId, $folderId)
    {
        abort_unless($this->isAdmin(), 403);
        $folder = Folder::where('user_id', $userId)->findOrFail($folderId);

        return $this->indexSubfolders($request, $folder->id);
    }

    public function indexMyFolderFiles(Request $request, $folderId)
    {
        return $this->indexFolderFilesForUser($request, (int) $request->user()->id, (int) $folderId);
    }

    public function indexAdminUserFolderFiles(Request $request, $userId, $folderId)
    {
        // abort_unless($this->isAdmin(), 403);

        return $this->indexFolderFilesForUser($request, (int) $userId, (int) $folderId);
    }

    public function indexMySubfolderFiles(Request $request, $folderId, $subfolderId)
    {
        $folder = Folder::where('user_id', $request->user()->id)->findOrFail($folderId);
        $subfolder = FolderSubfolder::where('folder_id', $folder->id)->findOrFail($subfolderId);
        $request->merge(['sub_folder' => $subfolder->name]);

        return $this->indexFolderFilesForUser($request, (int) $request->user()->id, (int) $folder->id);
    }

    public function indexAdminUserSubfolderFiles(Request $request, $userId, $folderId, $subfolderId)
    {
        // abort_unless($this->isAdmin(), 403);
        $folder = Folder::where('user_id', $userId)->findOrFail($folderId);
        $subfolder = FolderSubfolder::where('folder_id', $folder->id)->findOrFail($subfolderId);
        $request->merge(['sub_folder' => $subfolder->name]);

        return $this->indexFolderFilesForUser($request, (int) $userId, (int) $folder->id);
    }

    private function indexFolderFilesForUser(Request $request, int $userId, int $folderId)
    {
        // if (!$this->isAdmin()) {
        //     abort_unless($userId === (int) $request->user()->id, 403);
        // }

        $folder = Folder::where('user_id', $userId)->findOrFail($folderId);
        $search = trim((string) $request->input('search', ''));
        $subfolder = trim((string) $request->input('sub_folder', ''));
        $files = FolderFile::where('user_id', $userId)
            ->where('folder_id', $folder->id)
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($fileQuery) use ($search) {
                    $fileQuery->where('name', 'like', "%{$search}%")
                        ->orWhere('sub_folder', 'like', "%{$search}%")
                        ->orWhere('type', 'like', "%{$search}%");
                    if ($this->isAdmin()) {
                        $fileQuery->orWhere('admin_note', 'like', "%{$search}%");
                    }
                });
            })
            ->when($subfolder !== '' && $subfolder !== 'all', fn ($query) => $query->where('sub_folder', $subfolder))
            ->orderByDesc('created_at')
            ->paginate(min(max($request->integer('per_page', 20), 1), 100))
            ->withQueryString();

        $disk = Storage::disk('public');
        $subfolderIds = FolderSubfolder::where('folder_id', $folder->id)
            ->pluck('id', 'name');
        $data = $files->getCollection()->map(function (FolderFile $file) use ($disk, $subfolderIds) {
            $mimeType = $file->file_path && $disk->exists($file->file_path)
                ? ($disk->mimeType($file->file_path) ?: 'application/octet-stream')
                : 'application/octet-stream';

            return [
                'id' => $file->id,
                'folder_id' => $file->folder_id,
                'user_id' => $file->user_id,
                'name' => $file->name,
                'sub_folder' => $file->sub_folder,
                'subfolder_id' => $file->sub_folder !== null
                    ? ($subfolderIds[$file->sub_folder] ?? null)
                    : null,
                'uploaded_by' => $file->uploaded_by,
                'type' => $file->type,
                'mime_type' => $mimeType,
                'size' => $file->size,
                'uploaded_at' => $file->uploaded_at,
                'start_date' => $file->start_date,
                'end_date' => $file->end_date,
                'cancellation_date' => $file->cancellation_date,
                'admin_note' => $this->isAdmin() ? $file->admin_note : null,
                'view_url' => url("/api/v1/files/{$file->id}/view"),
                'download_url' => url("/api/v1/files/{$file->id}/download"),
                'can_preview' => in_array($mimeType, self::PREVIEWABLE_MIMES, true),
                'can_print' => $mimeType === 'application/pdf',
                'can_download' => true,
            ];
        })->values();

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'pagination' => [
                'current_page' => $files->currentPage(),
                'last_page' => $files->lastPage(),
                'per_page' => $files->perPage(),
                'total' => $files->total(),
                'from' => $files->firstItem(),
                'to' => $files->lastItem(),
            ],
        ]);
    }

    /**
     * API: List subfolders belonging to a folder.
     */
    public function indexSubfolders(Request $request, $folderId)
    {
        $folder = Folder::findOrFail($folderId);
        $this->authorizeFolder($folder);
        $search = trim((string) $request->input('search', ''));
        $subfolders = FolderSubfolder::where('folder_id', $folder->id)
            ->when($search !== '', fn ($query) => $query->where('name', 'like', "%{$search}%"))
            ->withCount(['files' => fn ($query) => $query->where('folder_id', $folder->id)])
            ->orderBy('name')
            ->paginate(min(max($request->integer('per_page', 20), 1), 100))
            ->withQueryString();

        return response()->json([
            'status' => 'success',
            'data' => $subfolders->getCollection()->map(fn ($subfolder) => [
                'id' => $subfolder->id,
                'folder_id' => $subfolder->folder_id,
                'name' => $subfolder->name,
                'file_count' => $subfolder->files_count,
            ])->values(),
            'pagination' => [
                'current_page' => $subfolders->currentPage(),
                'last_page' => $subfolders->lastPage(),
                'per_page' => $subfolders->perPage(),
                'total' => $subfolders->total(),
                'from' => $subfolders->firstItem(),
                'to' => $subfolders->lastItem(),
            ],
        ]);
    }

    /**
     * API: Create a subfolder in a folder.
     */
    public function storeSubfolder(Request $request, $folderId)
    {
        $folder = Folder::findOrFail($folderId);
        $this->authorizeFolder($folder);
        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
        ]);
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:30',
                'regex:/^(?![0-9])/',
                Rule::unique('folder_subfolders', 'name')->where(fn ($query) => $query->where('folder_id', $folder->id)),
            ],
        ], [
            'name.required' => 'Subfolder name is required.',
            'name.max' => 'Subfolder name cannot exceed 30 characters.',
            'name.regex' => 'Subfolder name cannot start with a number.',
            'name.unique' => 'A subfolder with this name already exists in this folder.',
        ]);

        $subfolder = FolderSubfolder::create([
            'folder_id' => $folder->id,
            'name' => $validated['name'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Subfolder created successfully.',
            'data' => [
                'id' => $subfolder->id,
                'folder_id' => $subfolder->folder_id,
                'name' => $subfolder->name,
                'file_count' => 0,
            ],
        ], 201);
    }

    /**
     * API: Rename a subfolder and its associated files.
     */
    public function updateSubfolder(Request $request, $id)
    {
        $subfolder = FolderSubfolder::findOrFail($id);
        $this->authorizeFolder($subfolder->folder);
        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
        ]);
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:30',
                'regex:/^(?![0-9])/',
                Rule::unique('folder_subfolders', 'name')
                    ->where(fn ($query) => $query->where('folder_id', $subfolder->folder_id))
                    ->ignore($subfolder->id),
            ],
        ], [
            'name.required' => 'Subfolder name is required.',
            'name.max' => 'Subfolder name cannot exceed 30 characters.',
            'name.regex' => 'Subfolder name cannot start with a number.',
            'name.unique' => 'A subfolder with this name already exists in this folder.',
        ]);

        DB::transaction(function () use ($subfolder, $validated) {
            FolderFile::where('folder_id', $subfolder->folder_id)
                ->where('sub_folder', $subfolder->name)
                ->update(['sub_folder' => $validated['name']]);
            $subfolder->update(['name' => $validated['name']]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Subfolder updated successfully.',
            'data' => [
                'id' => $subfolder->id,
                'folder_id' => $subfolder->folder_id,
                'name' => $subfolder->name,
                'file_count' => FolderFile::where('folder_id', $subfolder->folder_id)
                    ->where('sub_folder', $subfolder->name)
                    ->count(),
            ],
        ]);
    }

    /**
     * API: Delete an empty subfolder.
     */
    public function deleteSubfolder($id)
    {
        $subfolder = FolderSubfolder::findOrFail($id);
        $this->authorizeFolder($subfolder->folder);
        $fileCount = FolderFile::where('folder_id', $subfolder->folder_id)
            ->where('sub_folder', $subfolder->name)
            ->count();

        if ($fileCount > 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Move or delete the files in this subfolder before deleting it.',
            ], 409);
        }

        $subfolder->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Subfolder deleted successfully.',
        ]);
    }

    /**
     * API: Create a new folder
     */
    public function createFolder(Request $request)
    {
        $authUser = auth()->user();
        $isAdmin = $this->isAdmin();

        // Default or sanitize user_id
        if (!$isAdmin) {
            $request->merge(['user_id' => $authUser->id]);
        } elseif (!$request->filled('user_id')) {
            $request->merge(['user_id' => $authUser->id]);
        }

        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
        ]);
        $validated = $request->validate([
            'user_id' => 'required|exists:users,id',
            'name'    => ['required', 'string', 'max:30', 'regex:/^(?![0-9])/'],
        ], [
            'name.required' => 'Folder name is required.',
            'name.max'      => 'Folder name cannot exceed 30 characters.',
            'name.regex'    => 'Folder name cannot start with a number.',
        ]);

        $folder = Folder::create([
            'user_id' => $validated['user_id'],
            'name'    => trim($validated['name']),
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Folder created successfully',
            'data'    => [
                'id'        => $folder->id,
                'name'      => $folder->name,
                'fileCount' => 0,
            ],
        ], 201);
    }

    /**
     * API: Rename / update folder
     */
    public function updateFolder(Request $request, $id)
    {
        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
        ]);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:30', 'regex:/^(?![0-9])/'],
        ], [
            'name.required' => 'Folder name is required.',
            'name.max'      => 'Folder name cannot exceed 30 characters.',
            'name.regex'    => 'Folder name cannot start with a number.',
        ]);

        $folder = Folder::findOrFail($id);
        $this->authorizeFolder($folder);
        $folder->update(['name' => trim($validated['name'])]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Folder updated successfully',
            'data'    => [
                'id'        => $folder->id,
                'name'      => $folder->name,
                'fileCount' => $folder->files()->count(),
            ],
        ]);
    }

    /**
     * API: Delete folder and its files
     */
    public function deleteFolder($id)
    {
        $folder = Folder::findOrFail($id);
        // $this->authorizeFolder($folder);
        $userId = $folder->user_id;
        $deletedFileCount = $folder->files()->count();

        $folder->delete();

        // Update user's total_files
        if ($userId) {
            $user = User::find($userId);
            if ($user) {
                $user->total_files = FolderFile::where('user_id', $userId)->count();
                $user->files_modified = (int) ($user->files_modified ?? 0) + 1;
                $user->save();
            }
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Folder and files deleted successfully',
        ]);
    }

    /**
     * API: Store a new file in a folder
     */
    public function storeFile(Request $request)
    {
        $authUser = auth()->user();
        $isAdmin = $this->isAdmin();
        if (!$isAdmin) {
            $request->merge(['user_id' => $authUser->id]);
        } elseif (!$request->filled('user_id') && $request->filled('folder_id')) {
            $f = Folder::find($request->input('folder_id'));
            if ($f) {
                $request->merge(['user_id' => $f->user_id]);
            }
        }

        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
            'sub_folder' => is_string($request->input('sub_folder')) ? trim($request->input('sub_folder')) : $request->input('sub_folder'),
        ]);
        $validated = $request->validate([
            'folder_id'         => 'required|exists:folders,id',
            'user_id'           => 'required|exists:users,id',
            'name'              => ['required', 'string', 'max:100', 'regex:/^(?![0-9])/'],
            'sub_folder'        => ['nullable', 'string', 'max:30', 'regex:/^(?![0-9])/'],
            'uploaded_by'       => 'nullable|string|max:255',
            'type'              => 'nullable|string|max:50',
            'size'              => 'nullable|string|max:50',
            'start_date'        => 'nullable|string',
            'end_date'          => 'nullable|string',
            'cancellation_date' => 'nullable|string',
            'admin_note'        => 'nullable|string',
            'data'              => 'nullable',
        ], [
            'name.required'     => 'File name is required.',
            'name.max'          => 'File name cannot exceed 100 characters.',
            'name.regex'        => 'File name cannot start with a number.',
            'sub_folder.max'    => 'Subfolder name cannot exceed 30 characters.',
            'sub_folder.regex'  => 'Subfolder name cannot start with a number.',
        ]);
        $folder = Folder::findOrFail($validated['folder_id']);
        abort_unless(
            (int) $folder->user_id === (int) $validated['user_id'],
            422,
            'The selected folder does not belong to this user.'
        );
        $this->authorizeFolder($folder);
        if (!$this->isAdmin() && !empty($validated['admin_note'])) {
            abort(403);
        }

        $fileUrl = null;
        $filePath = null;
        $request->validate(['file' => 'nullable|file|max:51200']);

        if ($request->hasFile('file')) {
            $uploadedFile = $request->file('file');
            $ext = strtolower($uploadedFile->getClientOriginalExtension());
            $mime = $uploadedFile->getMimeType();

            if (in_array($ext, self::BLOCKED_EXTENSIONS, true)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => "File type \".{$ext}\" is not allowed for security reasons.",
                ], 422);
            }

            if (in_array($mime, self::BLOCKED_MIMES, true)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => "This file type is not allowed for security reasons.",
                ], 422);
            }

            $path = $uploadedFile->store('uploads', 'public');
            $filePath = $path;
            $fileUrl = Storage::url($path);
        }

        if (!empty($validated['sub_folder'])) {
            FolderSubfolder::firstOrCreate([
                'folder_id' => $validated['folder_id'],
                'name' => $validated['sub_folder'],
            ]);
        }

        $folderFile = FolderFile::create([
            'folder_id'         => $validated['folder_id'],
            'user_id'           => $validated['user_id'],
            'name'              => $validated['name'],
            'sub_folder'        => $validated['sub_folder'] ?? null,
            'uploaded_by'       => $validated['uploaded_by'] ?? null,
            'type'              => $validated['type'] ?? 'doc',
            'size'              => $validated['size'] ?? '512 KB',
            'file_path'         => $filePath,
            'url'               => $fileUrl,
            'uploaded_at'       => now()->format('d/m/Y h:i A'),
            'start_date'        => $validated['start_date'] ?? now()->format('Y-m-d'),
            'end_date'          => $validated['end_date'] ?? null,
            'cancellation_date' => $validated['cancellation_date'] ?? null,
            'admin_note'        => $validated['admin_note'] ?? null,
            'data'              => is_array($validated['data'] ?? null) ? $validated['data'] : ['title' => $validated['name']],
        ]);

        // Update user total_files count
        $user = User::find($validated['user_id']);
        if ($user) {
            $user->total_files = FolderFile::where('user_id', $user->id)->count();
            $user->files_modified = (int) ($user->files_modified ?? 0) + 1;
            $user->save();
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'File added successfully',
            'data'    => [
                'id'               => $folderFile->id,
                'folder_id'        => $folderFile->folder_id,
                'name'             => $folderFile->name,
                'subFolder'        => $folderFile->sub_folder,
                'sub_folder'       => $folderFile->sub_folder,
                'uploadedBy'       => $folderFile->uploaded_by ?: ($user ? $user->name : 'User'),
                'type'             => $folderFile->type,
                'size'             => $folderFile->size,
                'uploadedAt'       => $folderFile->uploaded_at,
                'startDate'        => $folderFile->start_date ?: '',
                'endDate'          => $folderFile->end_date ?: '',
                'cancellationDate' => $folderFile->cancellation_date ?: '',
                'adminNote'        => $folderFile->admin_note ?: '',
                'url'              => "/files/{$folderFile->id}/view",
                'data'             => $folderFile->data ?: ['title' => $folderFile->name],
            ],
        ], 201);
    }

    /**
     * API: Store up to 10 documents, 10 images, and 10 videos in one request.
     */
    public function storeFiles(Request $request)
    {
        $subFolder = $request->input('sub_folder');
        $authUser = auth()->user();
        $isAdmin = $this->isAdmin();
        if (!$isAdmin) {
            $request->merge(['user_id' => $authUser->id]);
        } elseif (!$request->filled('user_id') && $request->filled('folder_id')) {
            $f = Folder::find($request->input('folder_id'));
            if ($f) {
                $request->merge(['user_id' => $f->user_id]);
            }
        }

        $names = $request->input('names');
        $request->merge([
            'sub_folder' => is_string($subFolder) ? trim($subFolder) : $subFolder,
            'names' => is_array($names)
                ? array_map(static fn ($name) => is_string($name) ? trim($name) : $name, $names)
                : $names,
        ]);
        $validated = $request->validate([
            'folder_id' => 'required|exists:folders,id',
            'user_id' => 'required|exists:users,id',
            'file_count' => 'required|integer|min:1|max:30',
            'files' => 'required|array|min:1|max:30',
            'files.*' => 'required|file|max:51200',
            'names' => 'required|array|min:1|max:30',
            'names.*' => ['required', 'string', 'max:100', 'regex:/^(?![0-9])/'],
            'sub_folder' => ['nullable', 'string', 'max:30', 'regex:/^(?![0-9])/'],
            'uploaded_by' => 'nullable|string|max:255',
            'admin_note' => 'nullable|string',
        ], [
            'names.*.max' => 'File name cannot exceed 100 characters.',
            'names.*.regex' => 'File name cannot start with a number.',
            'sub_folder.max' => 'Subfolder name cannot exceed 30 characters.',
            'sub_folder.regex' => 'Subfolder name cannot start with a number.',
        ]);

        $folder = Folder::findOrFail($validated['folder_id']);
        if ((int) $folder->user_id !== (int) $validated['user_id']) {
            return response()->json([
                'status' => 'error',
                'message' => 'The selected folder does not belong to this user.',
            ], 422);
        }
        $this->authorizeFolder($folder);
        if (!$this->isAdmin() && !empty($validated['admin_note'])) {
            abort(403);
        }
        if (!$this->isAdmin() && !empty($validated['admin_note'])) {
            abort(403);
        }

        $uploads = $request->file('files');
        if (count($uploads) !== (int) $validated['file_count']) {
            return response()->json([
                'status' => 'error',
                'message' => 'The server did not receive all selected files. Configure PHP to accept at least 30 files per request and ensure the request size limit supports the selected files.',
            ], 422);
        }
        if (count($validated['names']) !== count($uploads)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Each selected file must have a valid file name.',
            ], 422);
        }

        $counts = ['file' => 0, 'image' => 0, 'video' => 0];
        $types = [];
        $imageExtensions = ['png', 'jpg', 'jpeg', 'webp', 'gif', 'svg', 'bmp', 'tiff', 'heic'];
        $videoExtensions = ['mp4', 'webm', 'ogg', 'mov', 'mkv', 'avi', '3gp', 'wmv', 'flv', 'm4v'];

        foreach ($uploads as $index => $upload) {
            $extension = strtolower($upload->getClientOriginalExtension());
            $mime = $upload->getMimeType();

            if (in_array($extension, self::BLOCKED_EXTENSIONS, true)) {
                return response()->json([
                    'status' => 'error',
                    'message' => "File type \".{$extension}\" is not allowed for security reasons.",
                ], 422);
            }
            if (in_array($mime, self::BLOCKED_MIMES, true)) {
                return response()->json([
                    'status' => 'error',
                    'message' => "File type for \"{$upload->getClientOriginalName()}\" is not allowed for security reasons.",
                ], 422);
            }

            $category = str_starts_with($mime, 'image/') || in_array($extension, $imageExtensions, true)
                ? 'image'
                : (str_starts_with($mime, 'video/') || in_array($extension, $videoExtensions, true)
                    ? 'video'
                    : 'file');
            $counts[$category]++;
            $types[$index] = match ($category) {
                'image' => 'photo',
                'video' => 'video',
                default => match ($extension) {
                    'pdf' => 'pdf',
                    'xls', 'xlsx', 'csv' => 'excel',
                    default => 'doc',
                },
            };
        }

        foreach ($counts as $category => $count) {
            if ($count > 10) {
                $label = $category === 'image' ? 'images' : ($category === 'video' ? 'videos' : 'files');

                return response()->json([
                    'status' => 'error',
                    'message' => "You can upload a maximum of 10 {$label} in one request.",
                ], 422);
            }
        }

        $storedPaths = [];
        try {
            $createdFiles = DB::transaction(function () use ($validated, $uploads, $types, &$storedPaths) {
                $user = User::findOrFail($validated['user_id']);
                $createdFiles = [];

                if (!empty($validated['sub_folder'])) {
                    FolderSubfolder::firstOrCreate([
                        'folder_id' => $validated['folder_id'],
                        'name' => $validated['sub_folder'],
                    ]);
                }

                foreach ($uploads as $index => $upload) {
                    $path = $upload->store('uploads', 'public');
                    if (!$path) {
                        throw new \RuntimeException("Could not store uploaded file {$upload->getClientOriginalName()}.");
                    }
                    $storedPaths[] = $path;

                    $originalName = $validated['names'][$index] ?? $upload->getClientOriginalName();
                    $file = FolderFile::create([
                        'folder_id' => $validated['folder_id'],
                        'user_id' => $validated['user_id'],
                        'name' => $originalName,
                        'sub_folder' => $validated['sub_folder'] ?? null,
                        'uploaded_by' => $validated['uploaded_by'] ?? $user->name,
                        'type' => $types[$index],
                        'size' => $this->formatFileSize($upload->getSize()),
                        'file_path' => $path,
                        'url' => Storage::url($path),
                        'uploaded_at' => now()->format('d/m/Y h:i A'),
                        'start_date' => now()->format('Y-m-d'),
                        'admin_note' => $validated['admin_note'] ?? null,
                        'data' => ['title' => $originalName],
                    ]);

                    $createdFiles[] = [
                        'id' => $file->id,
                        'folder_id' => $file->folder_id,
                        'name' => $file->name,
                        'subFolder' => $file->sub_folder,
                        'sub_folder' => $file->sub_folder,
                        'uploadedBy' => $file->uploaded_by,
                        'type' => $file->type,
                        'size' => $file->size,
                        'uploadedAt' => $file->uploaded_at,
                        'startDate' => $file->start_date,
                        'endDate' => '',
                        'cancellationDate' => '',
                        'adminNote' => $file->admin_note ?: '',
                        'url' => "/files/{$file->id}/view",
                        'data' => $file->data,
                    ];
                }

                $user->total_files = FolderFile::where('user_id', $user->id)->count();
                $user->files_modified = (int) ($user->files_modified ?? 0) + count($createdFiles);
                $user->save();

                return $createdFiles;
            });
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($storedPaths);
            throw $exception;
        }

        return response()->json([
            'status' => 'success',
            'message' => count($createdFiles) . ' file(s) uploaded successfully.',
            'data' => $createdFiles,
        ], 201);
    }

    private function formatFileSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }

        $units = ['KB', 'MB', 'GB'];
        $size = $bytes / 1024;
        foreach ($units as $unit) {
            if ($size < 1024 || $unit === 'GB') {
                return round($size, 1) . ' ' . $unit;
            }
            $size /= 1024;
        }

        return round($size, 1) . ' GB';
    }

    /**
     * API: Update file details (dates, notes, name)
     */
    public function updateFile(Request $request, $id)
    {
        $name = $request->input('name');
        if (is_string($name)) {
            $request->merge(['name' => trim($name)]);
        }
        $validated = $request->validate([
            'name'              => ['sometimes', 'required', 'string', 'max:100', 'regex:/^(?![0-9])/'],
            'start_date'        => 'nullable|string',
            'end_date'          => 'nullable|string',
            'cancellation_date' => 'nullable|string',
            'admin_note'        => 'nullable|string',
        ], [
            'name.required' => 'File name is required.',
            'name.max'      => 'File name cannot exceed 100 characters.',
            'name.regex'    => 'File name cannot start with a number.',
        ]);

        $file = FolderFile::findOrFail($id);
        $this->authorizeFile($file);
        // if (!$this->isAdmin() && array_key_exists('admin_note', $validated)) {
        //     abort(403);
        // }
        $file->update($validated);

        if ($file->user_id) {
            $user = User::find($file->user_id);
            if ($user) {
                $user->files_modified = (int) ($user->files_modified ?? 0) + 1;
                $user->save();
            }
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'File updated successfully',
            'data'    => $file,
        ]);
    }

    /**
     * API: Update file admin note
     */
    public function updateFileNote(Request $request, $id)
    {
        abort_unless($this->isAdmin(), 403);
        $validated = $request->validate([
            'admin_note' => 'nullable|string',
        ]);

        $file = FolderFile::findOrFail($id);
        $this->authorizeFile($file);
        $file->update(['admin_note' => $validated['admin_note'] ?? '']);

        if ($file->user_id) {
            $user = User::find($file->user_id);
            if ($user) {
                $user->files_modified = (int) ($user->files_modified ?? 0) + 1;
                $user->save();
            }
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Admin note updated',
            'data'    => $file,
        ]);
    }

    /**
     * API: Delete file
     */
    public function deleteFile($id)
    {
        $file = FolderFile::findOrFail($id);
        $this->authorizeFile($file);
        $userId = $file->user_id;

        $file->delete();

        if ($userId) {
            $user = User::find($userId);
            if ($user) {
                $user->total_files = FolderFile::where('user_id', $userId)->count();
                $user->files_modified = (int) ($user->files_modified ?? 0) + 1;
                $user->save();
            }
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'File deleted successfully',
        ]);
    }

    /**
     * API / Web: View uploaded file directly as-is in a new tab
     */
    public function viewFile($id)
    {
        $file = FolderFile::findOrFail($id);
        $this->authorizeFile($file);

        $disk = Storage::disk('public');
        $targetPath = $this->resolvePublicFilePath($file);
        $mimeType = $disk->mimeType($targetPath) ?: 'application/octet-stream';
        if (!in_array($mimeType, self::PREVIEWABLE_MIMES, true)) {
            return response()->view('files.unsupported-preview', [
                'file' => $file,
                'downloadUrl' => request()->is('api/*')
                    ? url("/api/v1/files/{$file->id}/download")
                    : route('files.download', $file->id),
            ]);
        }

        return $disk->response($targetPath, $file->name ?: basename($targetPath), [
            'Content-Type' => $mimeType,
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    /**
     * API / Web: Stream raw file content for in-browser viewer parsing
     */
    public function rawFile($id)
    {
        $file = FolderFile::findOrFail($id);
        $this->authorizeFile($file);

        $disk = Storage::disk('public');
        $targetPath = $this->resolvePublicFilePath($file);

        return $disk->response($targetPath, $file->name ?: basename($targetPath), [
            'Access-Control-Allow-Origin' => '*',
        ], 'inline');
    }

    /**
     * Web: Force-download a file with the original file name.
     */
    public function downloadFile($id)
    {
        $file = FolderFile::findOrFail($id);
        $this->authorizeFile($file);

        $disk = Storage::disk('public');
        $targetPath = $this->resolvePublicFilePath($file);
        $downloadName = $file->name ?: basename($targetPath);

        return $disk->download($targetPath, $downloadName);
    }
}
