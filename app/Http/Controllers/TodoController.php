<?php

namespace App\Http\Controllers;

use App\Models\Todo;
use App\Models\TodoAttachment;
use App\Models\TodoHistory;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class TodoController extends Controller
{
    private function isAdmin(): bool
    {
        return strtolower((string) auth()->user()?->role) === 'admin';
    }

    private function requireAdmin(): void
    {
        abort_unless($this->isAdmin(), 403);
    }

    private function recordAssignmentChanges(Todo $todo, array $beforeIds, array $afterIds, ?array $handoff = null): void
    {
        $beforeIds = array_values(array_unique(array_map('intval', $beforeIds)));
        $afterIds = array_values(array_unique(array_map('intval', $afterIds)));
        $actor = auth()->user();
        $affectedIds = array_values(array_unique(array_merge(
            array_diff($afterIds, $beforeIds),
            array_diff($beforeIds, $afterIds)
        )));
        $userNames = User::whereIn('id', $affectedIds)->pluck('name', 'id');

        foreach (array_diff($beforeIds, $afterIds) as $userId) {
            $cycleId = $this->activeAssignmentCycleId($todo, (int) $userId);
            TodoHistory::create([
                'todo_id' => $todo->id,
                'actor_id' => $actor?->id,
                'actor_name' => $actor?->name ?? 'System',
                'affected_user_id' => $userId,
                'affected_user_name' => $userNames->get($userId, 'User'),
                'event_type' => 'unassigned',
                'from_value' => 'assigned',
                'to_value' => 'unassigned',
                'cycle_id' => $cycleId,
            ]);
        }

        foreach (array_diff($afterIds, $beforeIds) as $userId) {
            $entry = TodoHistory::create([
                'todo_id' => $todo->id,
                'actor_id' => $actor?->id,
                'actor_name' => $actor?->name ?? 'System',
                'affected_user_id' => $userId,
                'affected_user_name' => $userNames->get($userId, 'User'),
                'event_type' => 'assigned',
                'from_value' => 'unassigned',
                'to_value' => 'assigned',
                'from_user_name' => $handoff['from_user_name'] ?? null,
                'to_user_name' => $handoff['to_user_name'] ?? null,
            ]);
            $entry->cycle_id = $entry->id;
            $entry->save();
        }
    }

    private function assignmentHandoff(Todo $todo, array $beforeIds, array $afterIds): ?array
    {
        if ($todo->completed) {
            return null;
        }

        $removedIds = array_values(array_diff($beforeIds, $afterIds));
        $addedIds = array_values(array_diff($afterIds, $beforeIds));
        if (count($removedIds) !== 1 || count($addedIds) !== 1) {
            return null;
        }

        $names = User::whereIn('id', [$removedIds[0], $addedIds[0]])->pluck('name', 'id');
        if (!$names->has($removedIds[0]) || !$names->has($addedIds[0])) {
            return null;
        }

        return [
            'from_user_name' => $names->get($removedIds[0]),
            'to_user_name' => $names->get($addedIds[0]),
        ];
    }

    private function activeAssignmentCycleId(Todo $todo, int $userId): ?int
    {
        $assignment = TodoHistory::where('todo_id', $todo->id)
            ->where('affected_user_id', $userId)
            ->where('event_type', 'assigned')
            ->whereNotNull('cycle_id')
            ->orderByDesc('id')
            ->first();

        if (!$assignment) {
            return null;
        }

        $isClosed = TodoHistory::where('todo_id', $todo->id)
            ->where('affected_user_id', $userId)
            ->where('cycle_id', $assignment->cycle_id)
            ->where('event_type', 'unassigned')
            ->exists();

        return $isClosed ? null : (int) $assignment->cycle_id;
    }

    private function recordStatusChange(Todo $todo, int $userId, ?string $previousStatus, string $newStatus): void
    {
        if ($previousStatus === $newStatus) {
            return;
        }

        $actor = auth()->user();
        $affectedUser = User::find($userId);
        TodoHistory::create([
            'todo_id' => $todo->id,
            'actor_id' => $actor?->id,
            'actor_name' => $actor?->name ?? 'System',
            'affected_user_id' => $userId,
            'affected_user_name' => $affectedUser?->name ?? 'User',
            'event_type' => 'status_changed',
            'from_value' => $previousStatus,
            'to_value' => $newStatus,
            'cycle_id' => $this->activeAssignmentCycleId($todo, $userId),
        ]);
    }

    private function refreshAggregateStatus(Todo $todo): void
    {
        $assignments = DB::table('todo_user')->where('todo_id', $todo->id)->get();
        $todo->user_id = $assignments->first()?->user_id;
        $todo->completed = $assignments->isNotEmpty()
            && $assignments->every(fn ($assignment) => (bool) $assignment->completed);
        $todo->status = $todo->completed
            ? 'completed'
            : ($assignments->contains(fn ($assignment) => $assignment->status === 'in_progress') ? 'in_progress' : 'pending');
        $todo->save();
    }

    private function hasIncompleteAssignments(Todo $todo): bool
    {
        $assignments = DB::table('todo_user')
            ->where('todo_id', $todo->id)
            ->get(['completed', 'status']);

        if ($assignments->isNotEmpty()) {
            return $assignments->contains(
                fn ($assignment) => ! (bool) $assignment->completed
                    && strtolower((string) $assignment->status) !== 'completed'
            );
        }

        return $todo->user_id !== null
            && ! (bool) $todo->completed
            && strtolower((string) $todo->status) !== 'completed';
    }

    private function todoAttachmentsData(Todo $todo): array
    {
        return $todo->attachments->map(fn (TodoAttachment $attachment) => [
            'id' => $attachment->id,
            'name' => $attachment->original_name,
            'mime_type' => $attachment->mime_type,
            'size' => $attachment->size,
            'url' => url("/api/v1/todos/{$todo->id}/attachments/{$attachment->id}"),
        ])->values()->all();
    }

    private function storeTodoAttachments(Todo $todo, array $files, array &$storedPaths): void
    {
        foreach ($files as $file) {
            $path = $file->store("todos/{$todo->id}", 'local');
            if (!is_string($path)) {
                throw new RuntimeException('Unable to store a todo attachment.');
            }

            $storedPaths[] = $path;
            $todo->attachments()->create([
                'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'path' => $path,
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'size' => $file->getSize(),
            ]);
        }
    }

    private function deleteTodoAttachments(Todo $todo): void
    {
        $attachments = $todo->attachments()->get();
        $paths = $attachments->pluck('path')->all();
        if ($paths !== [] && !Storage::disk('local')->delete($paths)) {
            Log::warning('Failed to remove one or more files when deleting a todo.', [
                'todo_id' => $todo->id,
            ]);
        }
        $todo->attachments()->delete();
    }

    private function authorizeTodoAttachment(Request $request, Todo $todo): void
    {
        if ($this->isAdmin()) {
            return;
        }

        $userId = (int) $request->user()->id;
        abort_unless(
            (int) $todo->user_id === $userId || $todo->users()->whereKey($userId)->exists(),
            403
        );
    }

    public function showAttachment(Request $request, $id, $attachmentId)
    {
        $todo = Todo::findOrFail($id);
        $this->authorizeTodoAttachment($request, $todo);
        $attachment = $todo->attachments()->whereKey($attachmentId)->firstOrFail();
        $disk = Storage::disk('local');
        abort_unless($disk->exists($attachment->path), 404);

        return $disk->download($attachment->path, $attachment->original_name, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function deleteAttachment(Request $request, $id, $attachmentId)
    {
        $todo = Todo::findOrFail($id);
        $this->authorizeTodoAttachment($request, $todo);
        $attachment = $todo->attachments()->whereKey($attachmentId)->firstOrFail();

        if (!Storage::disk('local')->delete($attachment->path)) {
            Log::error('Failed to remove a todo attachment.', [
                'todo_id' => $todo->id,
                'attachment_id' => $attachment->id,
            ]);

            return response()->json([
                'message' => 'Unable to delete the task file. Please try again.',
            ], 500);
        }

        $attachment->delete();
        $todo->load('attachments');

        return response()->json([
            'message' => 'Task file deleted successfully.',
            'data' => [
                'id' => $todo->id,
                'attachments' => $this->todoAttachmentsData($todo),
            ],
        ]);
    }

    /**
     * API: List todos with optional user_id and status filters
     */
    public function index(Request $request)
    {
        $query = Todo::with(['user:id,name,email', 'users:id,name,email,role', 'attachments'])->orderBy('created_at', 'desc');
        $countQuery = Todo::query();
        $filterUserId = null;
        if (!$this->isAdmin()) {
            $filterUserId = (int) $request->user()->id;
        }

        // Filter by user_id: matches if user is in pivot table 'users' OR legacy 'user_id'
        if ($this->isAdmin() && $request->filled('user_id') && $request->input('user_id') !== 'all') {
            $filterUserId = (int) $request->input('user_id');
        }
        if ($filterUserId !== null) {
            $userFilter = function ($q) use ($filterUserId) {
                $q->where('user_id', $filterUserId)
                  ->orWhereHas('users', function ($uq) use ($filterUserId) {
                      $uq->where('users.id', $filterUserId);
                  });
            };
            $query->where($userFilter);
            $countQuery->where($userFilter);
        }

        $countByStatus = function (string $status) use ($countQuery, $filterUserId): int {
            $statusQuery = clone $countQuery;
            if ($filterUserId !== null) {
                $this->applyUserStatusFilter($statusQuery, $filterUserId, $status);
            } elseif ($status === 'pending') {
                $statusQuery->where(function ($q) {
                    $q->where(function ($sub) {
                        $sub->where('status', 'pending')->orWhereNull('status');
                    })->where('completed', false);
                });
            } elseif ($status === 'in_progress') {
                $statusQuery->where('status', 'in_progress');
            } else {
                $statusQuery->where(function ($q) {
                    $q->where('status', 'completed')->orWhere('completed', true);
                });
            }

            return $statusQuery->count();
        };
        $counts = [
            'total' => (clone $countQuery)->count(),
            'pending' => $countByStatus('pending'),
            'in_progress' => $countByStatus('in_progress'),
            'completed' => $countByStatus('completed'),
        ];

        // Filter by completion status: all, pending, in_progress, completed
        if ($request->filled('status') && $request->input('status') !== 'all') {
            $status = strtolower($request->input('status'));
            if ($filterUserId !== null && in_array($status, ['pending', 'in_progress', 'inprogress', 'completed'], true)) {
                $this->applyUserStatusFilter($query, $filterUserId, $status);
            } elseif ($status === 'completed') {
                $query->where(function ($q) {
                    $q->where('status', 'completed')->orWhere('completed', true);
                });
            } elseif ($status === 'in_progress' || $status === 'inprogress') {
                $query->where('status', 'in_progress');
            } elseif ($status === 'pending') {
                $query->where(function ($q) {
                    $q->where(function ($sub) {
                        $sub->where('status', 'pending')->orWhereNull('status');
                    })->where('completed', false);
                });
            }
        }

        $todos = $query->paginate(min(max($request->integer('per_page', 20), 1), 100))->withQueryString();
        $todos->through(function ($t) use ($filterUserId) {
            $effectiveStatus = strtolower($t->status ?: ($t->completed ? 'completed' : 'pending'));
            if ($effectiveStatus === 'inprogress') $effectiveStatus = 'in_progress';

            $assignedUsers = $t->users->map(fn($u) => [
                'id'        => $u->id,
                'name'      => $u->name,
                'email'     => $u->email,
                'role'      => $u->role,
                'status'    => strtolower($u->pivot->status ?: ($u->pivot->completed ? 'completed' : 'pending')),
                'completed' => (bool) ($u->pivot->completed || $u->pivot->status === 'completed'),
            ])->values()->all();

            // Fallback for legacy user_id if pivot was not populated
            if (empty($assignedUsers) && $t->user) {
                $assignedUsers = [[
                    'id'        => $t->user->id,
                    'name'      => $t->user->name,
                    'email'     => $t->user->email,
                    'role'      => $t->user->role,
                    'status'    => $effectiveStatus,
                    'completed' => (bool) $t->completed,
                ]];
            }

            $userStatuses = [];
            foreach ($assignedUsers as $au) {
                $userStatuses[$au['id']] = [
                    'status'    => $au['status'],
                    'completed' => $au['completed'],
                ];
            }
            $viewerStatus = $filterUserId !== null ? ($userStatuses[$filterUserId] ?? null) : null;

            $userIds = array_map(fn($u) => $u['id'], $assignedUsers);
            $userNames = array_map(fn($u) => $u['name'], $assignedUsers);

            return [
                'id'             => $t->id,
                'title'          => $t->title,
                'completed'      => $viewerStatus['completed'] ?? (bool) $t->completed,
                'status'         => $viewerStatus['status'] ?? $effectiveStatus,
                'due_date'       => $t->due_date?->format('Y-m-d'),
                'user_id'        => $userIds[0] ?? $t->user_id,
                'user_ids'       => $userIds,
                'assigned_users' => $assignedUsers,
                'user_statuses'  => $userStatuses,
                'attachments'    => $this->todoAttachmentsData($t),
                'userName'       => !empty($userNames) ? implode(', ', $userNames) : 'Unassigned',
                'created_at'     => $t->created_at ? $t->created_at->format('d/m/Y h:i A') : '',
            ];
        });

        return response()->json([
            'status' => 'success',
            'data'   => $todos->items(),
            'pagination' => [
                'current_page' => $todos->currentPage(),
                'last_page' => $todos->lastPage(),
                'per_page' => $todos->perPage(),
                'total' => $todos->total(),
                'from' => $todos->firstItem(),
                'to' => $todos->lastItem(),
            ],
            'counts' => $counts,
        ]);
    }

    public function previousForCurrentUser(Request $request)
    {
        $userId = auth()->id();
        $tasks = Todo::whereIn('id', TodoHistory::query()
                ->select('todo_id')
                ->where('affected_user_id', $userId)
                ->where('event_type', 'unassigned')
                ->distinct())
            ->whereDoesntHave('users', fn ($query) => $query->where('users.id', $userId))
            ->orderByDesc('updated_at')
            ->paginate(min(max($request->integer('per_page', 20), 1), 100))
            ->withQueryString();

        return response()->json([
            'status' => 'success',
            'data' => $tasks->getCollection()->map(fn ($task) => [
                'id' => $task->id,
                'title' => $task->title,
                'date' => $task->created_at?->format('d/m/Y h:i A') ?? '',
            ])->values(),
            'pagination' => [
                'current_page' => $tasks->currentPage(),
                'last_page' => $tasks->lastPage(),
                'per_page' => $tasks->perPage(),
                'total' => $tasks->total(),
                'from' => $tasks->firstItem(),
                'to' => $tasks->lastItem(),
            ],
        ]);
    }

    private function applyUserStatusFilter($query, int $userId, string $status): void
    {
        $statusFilter = function ($query, string $tableAlias) use ($status): void {
            if ($status === 'pending') {
                $query->where(function ($statusQuery) use ($tableAlias) {
                    $statusQuery->whereNull("{$tableAlias}.status")
                        ->orWhere("{$tableAlias}.status", 'pending');
                })->where("{$tableAlias}.completed", false);
            } elseif ($status === 'in_progress' || $status === 'inprogress') {
                $query->whereIn("{$tableAlias}.status", ['in_progress', 'inprogress']);
            } else {
                $query->where(function ($statusQuery) use ($tableAlias) {
                    $statusQuery->where("{$tableAlias}.status", 'completed')
                        ->orWhere("{$tableAlias}.completed", true);
                });
            }
        };

        $query->where(function ($filteredQuery) use ($userId, $statusFilter) {
            $filteredQuery->whereExists(function ($pivotQuery) use ($userId, $statusFilter) {
                $pivotQuery->selectRaw('1')
                    ->from('todo_user')
                    ->whereColumn('todo_user.todo_id', 'todos.id')
                    ->where('todo_user.user_id', $userId);
                $statusFilter($pivotQuery, 'todo_user');
            })->orWhere(function ($legacyQuery) use ($userId, $statusFilter) {
                $legacyQuery->where('todos.user_id', $userId)
                    ->whereNotExists(function ($pivotQuery) use ($userId) {
                        $pivotQuery->selectRaw('1')
                            ->from('todo_user')
                            ->whereColumn('todo_user.todo_id', 'todos.id')
                            ->where('todo_user.user_id', $userId);
                    });
                $statusFilter($legacyQuery, 'todos');
            });
        });
    }

    /**
     * API: Store a new todo task (can be created separately, or assigned to multiple users)
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title'      => 'required|string|max:255',
            'user_ids'   => 'nullable|array',
            'user_ids.*' => 'exists:users,id',
            'user_id'    => 'nullable|exists:users,id',
            'completed'  => 'nullable|boolean',
            'status'     => 'nullable|string|in:pending,in_progress,completed',
            'due_date'   => 'nullable|date_format:Y-m-d',
            'attachments' => 'sometimes|array|max:10',
            'attachments.*' => 'required|file|max:10240',
        ], [
            'title.required' => 'Task description is required.',
        ]);

        $userIds = $validated['user_ids'] ?? [];
        if (empty($userIds) && !empty($validated['user_id'])) {
            $userIds = [(int)$validated['user_id']];
        }

        $authUser = auth()->user();
        $isAdmin = $this->isAdmin();
        if (!$isAdmin) {
            $userIds = [(int) $authUser->id];
        }

        // When admin creates a task, validate that at least one user is assigned
        if ($isAdmin && empty($userIds)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Please select at least one user to assign this task.',
                'errors'  => [
                    'user_ids' => ['Please select at least one user to assign this task.']
                ]
            ], 422);
        }

        $primaryUserId = !empty($userIds) ? $userIds[0] : null;

        $status = $isAdmin
            ? 'pending'
            : ($validated['status'] ?? (($validated['completed'] ?? false) ? 'completed' : 'pending'));
        $completed = !$isAdmin && ($status === 'completed' || (bool) ($validated['completed'] ?? false));

        $uploadedFiles = $request->file('attachments', []);
        $storedPaths = [];
        try {
            $todo = DB::transaction(function () use ($validated, $userIds, $primaryUserId, $status, $completed, $uploadedFiles, &$storedPaths) {
                $todo = Todo::create([
                    'title'     => trim($validated['title']),
                    'user_id'   => $primaryUserId,
                    'status'    => $status,
                    'completed' => $completed,
                    'due_date'  => $validated['due_date'] ?? null,
                ]);

                if (!empty($userIds)) {
                    $syncData = [];
                    foreach ($userIds as $uid) {
                        $syncData[$uid] = [
                            'status'    => $status,
                            'completed' => $completed,
                        ];
                    }
                    $todo->users()->sync($syncData);
                    $this->recordAssignmentChanges($todo, [], $userIds);
                    foreach ($userIds as $userId) {
                        if ($status !== 'pending') {
                            $this->recordStatusChange($todo, (int) $userId, 'pending', $status);
                        }
                    }
                }

                $this->storeTodoAttachments($todo, $uploadedFiles, $storedPaths);

                return $todo;
            });
        } catch (Throwable $exception) {
            if ($storedPaths !== [] && !Storage::disk('local')->delete($storedPaths)) {
                Log::error('Failed to clean up todo attachments after task creation failed.');
            }
            throw $exception;
        }

        $todo->load(['user:id,name,email', 'users:id,name,email,role', 'attachments']);

        $assignedUsers = $todo->users->map(fn($u) => [
            'id'        => $u->id,
            'name'      => $u->name,
            'email'     => $u->email,
            'role'      => $u->role,
            'status'    => strtolower($u->pivot->status ?: ($u->pivot->completed ? 'completed' : 'pending')),
            'completed' => (bool) ($u->pivot->completed || $u->pivot->status === 'completed'),
        ])->values()->all();

        $userStatuses = [];
        foreach ($assignedUsers as $au) {
            $userStatuses[$au['id']] = [
                'status'    => $au['status'],
                'completed' => $au['completed'],
            ];
        }

        $userIds = array_map(fn($u) => $u['id'], $assignedUsers);
        $userNames = array_map(fn($u) => $u['name'], $assignedUsers);

        return response()->json([
            'status'  => 'success',
            'message' => 'Task created successfully',
            'data'    => [
                'id'             => $todo->id,
                'title'          => $todo->title,
                'completed'      => (bool) $todo->completed,
                'status'         => $todo->status ?: ($todo->completed ? 'completed' : 'pending'),
                'due_date'       => $todo->due_date?->format('Y-m-d'),
                'user_id'        => $primaryUserId,
                'user_ids'       => $userIds,
                'assigned_users' => $assignedUsers,
                'user_statuses'  => $userStatuses,
                'attachments'    => $this->todoAttachmentsData($todo),
                'userName'       => !empty($userNames) ? implode(', ', $userNames) : 'Unassigned',
                'created_at'     => $todo->created_at ? $todo->created_at->format('d/m/Y h:i A') : '',
            ],
        ], 201);
    }

    /**
     * API: Update a todo task (title, completion, assigned users)
     */
    public function update(Request $request, $id)
    {
        $todo = Todo::findOrFail($id);
        if (!$this->isAdmin()) {
            $userId = (int) $request->user()->id;
            $isAssigned = $todo->users()->whereKey($userId)->exists()
                || (int) $todo->user_id === $userId;
            $hasOtherAssignees = $todo->users()->where('users.id', '!=', $userId)->exists();
            abort_unless($isAssigned, 403);
            if ($hasOtherAssignees) {
                abort_if(
                    $request->exists('title')
                        || $request->exists('user_ids')
                        || $request->exists('status')
                        || $request->exists('completed'),
                    403
                );
            }
        }
        $previousUserIds = $todo->users()->pluck('users.id')->all();

        $validated = $request->validate([
            'title'      => 'nullable|string|max:255',
            'user_ids'   => 'nullable|array',
            'user_ids.*' => 'exists:users,id',
            'completed'  => 'nullable|boolean',
            'status'     => 'nullable|string|in:pending,in_progress,completed',
            'due_date'   => 'sometimes|nullable|date_format:Y-m-d',
            'attachments' => 'sometimes|array|max:10',
            'attachments.*' => 'required|file|max:10240',
            'remove_attachment_ids' => 'sometimes|array',
            'remove_attachment_ids.*' => 'required|integer',
        ]);

        $uploadedFiles = $request->file('attachments', []);
        $removeAttachmentIds = array_values(array_unique(array_map(
            'intval',
            $validated['remove_attachment_ids'] ?? []
        )));
        $removingAttachments = $todo->attachments()->whereIn('id', $removeAttachmentIds)->get();
        if ($removingAttachments->count() !== count($removeAttachmentIds)) {
            throw ValidationException::withMessages([
                'remove_attachment_ids' => ['One or more selected files do not belong to this task.'],
            ]);
        }

        $remainingAttachmentCount = $todo->attachments()->count()
            - $removingAttachments->count()
            + count($uploadedFiles);
        if ($remainingAttachmentCount > 10) {
            throw ValidationException::withMessages([
                'attachments' => ['A task can have up to 10 files. Remove a file before adding another.'],
            ]);
        }

        $storedPaths = [];
        $removedPaths = [];
        try {
            DB::transaction(function () use (
                $todo,
                $validated,
                $previousUserIds,
                $uploadedFiles,
                $removeAttachmentIds,
                &$storedPaths,
                &$removedPaths
            ) {
                if (isset($validated['title'])) {
                    $todo->title = trim($validated['title']);
                }
                if (array_key_exists('due_date', $validated)) {
                    $todo->due_date = $validated['due_date'];
                }
                if (isset($validated['status'])) {
                    $todo->status = $validated['status'];
                    $todo->completed = ($validated['status'] === 'completed');
                } elseif (isset($validated['completed'])) {
                    $todo->completed = (bool) $validated['completed'];
                    $todo->status = $todo->completed ? 'completed' : 'pending';
                }
                if (isset($validated['user_ids'])) {
                    $todo->users()->sync($validated['user_ids']);
                    $todo->user_id = !empty($validated['user_ids']) ? $validated['user_ids'][0] : null;
                    $this->recordAssignmentChanges(
                        $todo,
                        $previousUserIds,
                        $validated['user_ids'],
                        $this->assignmentHandoff($todo, $previousUserIds, $validated['user_ids'])
                    );
                }
                $todo->save();
                $this->storeTodoAttachments($todo, $uploadedFiles, $storedPaths);

                if ($removeAttachmentIds !== []) {
                    $removedPaths = $todo->attachments()
                        ->whereIn('id', $removeAttachmentIds)
                        ->pluck('path')
                        ->all();
                    $todo->attachments()->whereIn('id', $removeAttachmentIds)->delete();
                }
            });
        } catch (Throwable $exception) {
            if ($storedPaths !== [] && !Storage::disk('local')->delete($storedPaths)) {
                Log::error('Failed to clean up todo attachments after task update failed.', [
                    'todo_id' => $todo->id,
                ]);
            }
            throw $exception;
        }

        if ($removedPaths !== [] && !Storage::disk('local')->delete($removedPaths)) {
            Log::warning('Failed to remove one or more deleted todo attachments.', [
                'todo_id' => $todo->id,
            ]);
        }

        $todo->load(['user:id,name,email', 'users:id,name,email,role', 'attachments']);
        $assignedUsers = $todo->users->map(fn($u) => [
            'id'    => $u->id,
            'name'  => $u->name,
            'email' => $u->email,
            'role'  => $u->role,
        ])->values()->all();

        $userIds = array_map(fn($u) => $u['id'], $assignedUsers);
        $userNames = array_map(fn($u) => $u['name'], $assignedUsers);

        return response()->json([
            'status'  => 'success',
            'message' => 'Task updated successfully',
            'data'    => [
                'id'             => $todo->id,
                'title'          => $todo->title,
                'completed'      => (bool) $todo->completed,
                'status'         => $todo->status,
                'due_date'       => $todo->due_date?->format('Y-m-d'),
                'user_id'        => $todo->user_id,
                'user_ids'       => $userIds,
                'assigned_users' => $assignedUsers,
                'attachments'    => $this->todoAttachmentsData($todo),
                'userName'       => !empty($userNames) ? implode(', ', $userNames) : 'Unassigned',
                'created_at'     => $todo->created_at ? $todo->created_at->format('d/m/Y h:i A') : '',
            ],
        ]);
    }

    /**
     * API: Assign multiple users to a task
     */
    public function assignUsers(Request $request, $id)
    {
        $this->requireAdmin();
        $todo = Todo::findOrFail($id);
        $validated = $request->validate([
            'user_ids'   => 'present|array',
            'user_ids.*' => 'exists:users,id',
        ]);

        DB::transaction(function () use ($todo, $validated): void {
            $existingPivot = DB::table('todo_user')
                ->where('todo_id', $todo->id)
                ->get()
                ->keyBy('user_id');
            $previousUserIds = $existingPivot->keys()->all();

            $syncData = [];
            foreach ($validated['user_ids'] as $uid) {
                $existing = $existingPivot->get($uid);
                $syncData[$uid] = [
                    'status'    => $existing ? $existing->status : 'pending',
                    'completed' => $existing ? (bool) $existing->completed : false,
                ];
            }
            $todo->users()->sync($syncData);
            $this->recordAssignmentChanges(
                $todo,
                $previousUserIds,
                $validated['user_ids'],
                $this->assignmentHandoff($todo, $previousUserIds, $validated['user_ids'])
            );
            $this->refreshAggregateStatus($todo);
        });

        $todo->load(['users:id,name,email,role']);
        $assignedUsers = $todo->users->map(fn($u) => [
            'id'        => $u->id,
            'name'      => $u->name,
            'email'     => $u->email,
            'role'      => $u->role,
            'status'    => strtolower($u->pivot->status ?: ($u->pivot->completed ? 'completed' : 'pending')),
            'completed' => (bool) ($u->pivot->completed || $u->pivot->status === 'completed'),
        ])->values()->all();

        $userStatuses = [];
        foreach ($assignedUsers as $au) {
            $userStatuses[$au['id']] = [
                'status'    => $au['status'],
                'completed' => $au['completed'],
            ];
        }

        $userIds = array_map(fn($u) => $u['id'], $assignedUsers);
        $userNames = array_map(fn($u) => $u['name'], $assignedUsers);

        return response()->json([
            'status'  => 'success',
            'message' => 'Task assignees updated successfully',
            'data'    => [
                'id'             => $todo->id,
                'title'          => $todo->title,
                'completed'      => (bool) $todo->completed,
                'status'         => $todo->status,
                'due_date'       => $todo->due_date?->format('Y-m-d'),
                'user_id'        => $todo->user_id,
                'user_ids'       => $userIds,
                'assigned_users' => $assignedUsers,
                'user_statuses'  => $userStatuses,
                'userName'       => !empty($userNames) ? implode(', ', $userNames) : 'Unassigned',
            ],
        ]);
    }

    /**
     * API: Assign or unassign one user without replacing other task assignees.
     */
    public function setUserAssignment(Request $request, $id, $userId)
    {
        $validated = $request->validate([
            'assigned' => 'required|boolean',
        ]);
        $todo = Todo::findOrFail($id);
        $actor = $request->user();
        if (!$this->isAdmin()) {
            abort_unless((int) $actor->id === (int) $userId, 403);

            $isAssigned = DB::table('todo_user')
                ->where('todo_id', $todo->id)
                ->where('user_id', $actor->id)
                ->exists();
            abort_unless($isAssigned || (int) $todo->user_id === (int) $actor->id, 403);
        }

        $user = User::findOrFail($userId);
        $assigned = (bool) $validated['assigned'];

        DB::transaction(function () use ($todo, $user, $assigned): void {
            $pivotAssignments = DB::table('todo_user')
                ->where('todo_id', $todo->id)
                ->get()
                ->keyBy('user_id');
            $previousUserIds = $pivotAssignments->keys()->map(fn ($id) => (int) $id)->all();

            if (empty($previousUserIds) && $todo->user_id) {
                DB::table('todo_user')->insertOrIgnore([
                    'todo_id' => $todo->id,
                    'user_id' => $todo->user_id,
                    'status' => $todo->status ?: ($todo->completed ? 'completed' : 'pending'),
                    'completed' => (bool) $todo->completed,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $previousUserIds = [(int) $todo->user_id];
            }

            $isCurrentlyAssigned = in_array((int) $user->id, $previousUserIds, true);
            if ($assigned && !$isCurrentlyAssigned) {
                DB::table('todo_user')->insert([
                    'todo_id' => $todo->id,
                    'user_id' => $user->id,
                    'status' => 'pending',
                    'completed' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } elseif (!$assigned && $isCurrentlyAssigned) {
                DB::table('todo_user')
                    ->where('todo_id', $todo->id)
                    ->where('user_id', $user->id)
                    ->delete();
            }

            $afterUserIds = DB::table('todo_user')
                ->where('todo_id', $todo->id)
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $this->recordAssignmentChanges($todo, $previousUserIds, $afterUserIds);
            $this->refreshAggregateStatus($todo);
        });

        $todo->load(['users:id,name,email,role']);
        $assignedUsers = $todo->users->map(fn ($assignedUser) => [
            'id' => $assignedUser->id,
            'name' => $assignedUser->name,
            'email' => $assignedUser->email,
            'role' => $assignedUser->role,
            'status' => strtolower($assignedUser->pivot->status ?: ($assignedUser->pivot->completed ? 'completed' : 'pending')),
            'completed' => (bool) ($assignedUser->pivot->completed || $assignedUser->pivot->status === 'completed'),
        ])->values()->all();

        $userStatuses = [];
        foreach ($assignedUsers as $assignedUser) {
            $userStatuses[$assignedUser['id']] = [
                'status' => $assignedUser['status'],
                'completed' => $assignedUser['completed'],
            ];
        }

        return response()->json([
            'status' => 'success',
            'message' => $assigned
                ? "Task assigned to {$user->name}."
                : "Task unassigned from {$user->name}.",
            'data' => [
                'id' => $todo->id,
                'title' => $todo->title,
                'completed' => (bool) $todo->completed,
                'status' => $todo->status,
                'due_date' => $todo->due_date?->format('Y-m-d'),
                'user_id' => $todo->user_id,
                'user_ids' => array_column($assignedUsers, 'id'),
                'assigned_users' => $assignedUsers,
                'user_statuses' => $userStatuses,
                'userName' => implode(', ', array_column($assignedUsers, 'name')) ?: 'Unassigned',
            ],
        ]);
    }

    /**
     * API: Bulk assign multiple tasks to multiple users
     */
    public function bulkAssign(Request $request)
    {
        $this->requireAdmin();
        $validated = $request->validate([
            'todo_ids'   => 'required|array|min:1',
            'todo_ids.*' => 'exists:todos,id',
            'user_ids'   => 'required|array|min:1',
            'user_ids.*' => 'exists:users,id',
            'action'     => 'nullable|string|in:attach,sync',
        ]);

        $action = $validated['action'] ?? 'attach';
        $todos = Todo::with('users')->whereIn('id', $validated['todo_ids'])->get();

        foreach ($todos as $todo) {
            $previousUserIds = $todo->users->pluck('id')->all();
            if ($action === 'sync') {
                $todo->users()->sync($validated['user_ids']);
                $todo->user_id = $validated['user_ids'][0] ?? null;
            } else {
                $todo->users()->syncWithoutDetaching($validated['user_ids']);
                if (!$todo->user_id) {
                    $todo->user_id = $validated['user_ids'][0] ?? null;
                }
            }
            $this->recordAssignmentChanges(
                $todo,
                $previousUserIds,
                $action === 'sync'
                    ? $validated['user_ids']
                    : array_values(array_unique(array_merge($previousUserIds, $validated['user_ids'])))
            );
            $this->refreshAggregateStatus($todo);
        }

        return response()->json([
            'status'  => 'success',
            'message' => count($validated['todo_ids']) . ' tasks assigned to ' . count($validated['user_ids']) . ' users successfully',
        ]);
    }

    /**
     * API: Toggle or set todo completion status (pending, in_progress, completed)
     */
    public function toggle(Request $request, $id)
    {
        $todo = Todo::with(['users:id,name,email,role'])->findOrFail($id);

        $newStatus = 'pending';
        if ($request->has('status')) {
            $newStatus = strtolower($request->input('status'));
            if ($newStatus === 'inprogress') $newStatus = 'in_progress';
            if (!in_array($newStatus, ['pending', 'in_progress', 'completed'])) {
                $newStatus = 'pending';
            }
        } elseif ($request->has('completed')) {
            $newStatus = $request->input('completed') ? 'completed' : 'pending';
        } else {
            $newStatus = $todo->completed ? 'pending' : 'completed';
        }
        $isCompleted = ($newStatus === 'completed');

        $authUser = auth()->user();
        $isAdmin = $this->isAdmin();

        $targetUserId = $request->input('user_id');
        if (!$isAdmin && $targetUserId && (int) $targetUserId !== (int) $authUser->id) {
            abort(403);
        }
        // Non-admin clients in user dashboard automatically target their own account
        if (!$targetUserId && !$isAdmin && $authUser) {
            $targetUserId = $authUser->id;
        }

        // If an admin attempts to update status without selecting a user, require user selection
        if ($isAdmin && !$targetUserId) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Please select a user first to update task status.',
            ], 422);
        }

        if ($targetUserId) {
            $targetUserId = (int) $targetUserId;
            $previousAssignment = \Illuminate\Support\Facades\DB::table('todo_user')
                ->where('todo_id', $todo->id)
                ->where('user_id', $targetUserId)
                ->first();
            $previousStatus = $previousAssignment
                ? strtolower($previousAssignment->status ?: ($previousAssignment->completed ? 'completed' : 'pending'))
                : null;

            if (!$previousAssignment) {
                if (!$isAdmin && (int) $todo->user_id !== $targetUserId) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Assign this task to the selected user before changing its status.',
                    ], 422);
                }
                $this->recordAssignmentChanges($todo, [], [$targetUserId]);
                DB::table('todo_user')->insert([
                    'todo_id' => $todo->id,
                    'user_id' => $targetUserId,
                    'status' => 'pending',
                    'completed' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Update ONLY this user's assignment in pivot table todo_user
            \Illuminate\Support\Facades\DB::table('todo_user')->updateOrInsert(
                ['todo_id' => $todo->id, 'user_id' => $targetUserId],
                ['status' => $newStatus, 'completed' => $isCompleted, 'updated_at' => now()]
            );
            $this->recordStatusChange($todo, $targetUserId, $previousStatus ?? 'pending', $newStatus);

            // Compute overall todo completion: all assigned completed => todo completed
            $allPivot = \Illuminate\Support\Facades\DB::table('todo_user')->where('todo_id', $todo->id)->get();
            if ($allPivot->isNotEmpty()) {
                $allCompleted = $allPivot->every(fn($p) => (bool)$p->completed);
                $hasInProgress = $allPivot->contains(fn($p) => $p->status === 'in_progress');
                $todo->completed = $allCompleted;
                $todo->status = $allCompleted ? 'completed' : ($hasInProgress ? 'in_progress' : 'pending');
                $todo->save();
            }
        } else {
            // No specific user_id and not an admin (fallback) => update base todo & sync
            $todo->status = $newStatus;
            $todo->completed = $isCompleted;
            $todo->save();

            \Illuminate\Support\Facades\DB::table('todo_user')->where('todo_id', $todo->id)->update([
                'status'     => $newStatus,
                'completed'  => $isCompleted,
                'updated_at' => now(),
            ]);
        }

        $todo->load(['users:id,name,email,role']);

        $assignedUsers = $todo->users->map(fn($u) => [
            'id'        => $u->id,
            'name'      => $u->name,
            'email'     => $u->email,
            'role'      => $u->role,
            'status'    => strtolower($u->pivot->status ?: ($u->pivot->completed ? 'completed' : 'pending')),
            'completed' => (bool) ($u->pivot->completed || $u->pivot->status === 'completed'),
        ])->values()->all();

        $userStatuses = [];
        foreach ($assignedUsers as $au) {
            $userStatuses[$au['id']] = [
                'status'    => $au['status'],
                'completed' => $au['completed'],
            ];
        }

        $label = ucfirst(str_replace('_', ' ', $newStatus));

        return response()->json([
            'status'  => 'success',
            'message' => "Task status updated to {$label}",
            'data'    => [
                'id'             => $todo->id,
                'completed'      => (bool) $todo->completed,
                'status'         => $todo->status,
                'assigned_users' => $assignedUsers,
                'user_statuses'  => $userStatuses,
            ],
        ]);
    }

    /**
     * API: Read a task timeline. Users may only read tasks assigned to them or
     * tasks they were previously assigned to.
     */
    public function history(Request $request, $id)
    {
        $authUser = auth()->user();
        if (!$authUser) {
            return response()->json(['status' => 'error', 'message' => 'Unauthenticated'], 401);
        }

        $isAdmin = $this->isAdmin();
        $todo = Todo::with('users:id')->findOrFail($id);
        if ($isAdmin) {
            $validated = $request->validate([
                'selected_user_id' => 'required|integer|exists:users,id',
            ]);
            $selectedUserId = (int) $validated['selected_user_id'];
            $isAssigned = $todo->users->contains('id', $selectedUserId)
                || (int) $todo->user_id === $selectedUserId;
            if (!$isAssigned) {
                return response()->json(['status' => 'error', 'message' => 'History is available only for tasks assigned to the selected user.'], 403);
            }
            $historyUserId = $selectedUserId;
        } else {
            $isAssigned = $todo->users->contains('id', $authUser->id)
                || (int) $todo->user_id === (int) $authUser->id;
            $historyUserId = (int) $authUser->id;
        }
        $wasAffected = TodoHistory::where('todo_id', $todo->id)
            ->where('affected_user_id', $authUser->id)
            ->exists();

        if (!$isAdmin && !$isAssigned && !$wasAffected) {
            return response()->json(['status' => 'error', 'message' => 'You are not allowed to view this task history.'], 403);
        }

        $history = $todo->histories()
            ->where('affected_user_id', $historyUserId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (TodoHistory $entry) => [
                'id' => $entry->id,
                'event_type' => $entry->event_type,
                'actor_name' => $entry->actor_name,
                'affected_user_id' => $entry->affected_user_id,
                'affected_user_name' => $entry->affected_user_name,
                'from_value' => $entry->from_value,
                'to_value' => $entry->to_value,
                'from_user_name' => $isAdmin ? $entry->from_user_name : null,
                'to_user_name' => $isAdmin ? $entry->to_user_name : null,
                'cycle_id' => $entry->cycle_id,
                'created_at' => $entry->created_at?->toISOString(),
            ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'todo' => ['id' => $todo->id, 'title' => $todo->title],
                'history' => $history,
            ],
        ]);
    }

    /**
     * API: Transfer a task from its current user to another active user.
     */
    public function handoff(Request $request, $id)
    {
        $actor = $request->user();
        if (!$actor) {
            return response()->json(['status' => 'error', 'message' => 'Unauthenticated'], 401);
        }

        if (strtolower($actor->role ?? 'user') === 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Admins should manage task assignments from the admin task panel.'], 403);
        }

        $validated = $request->validate([
            'target_user_id' => 'required|integer|exists:users,id',
        ]);
        $target = User::findOrFail($validated['target_user_id']);
        if ((int) $target->id === (int) $actor->id) {
            return response()->json(['status' => 'error', 'message' => 'Choose another person to reassign this task.'], 422);
        }
        if ($target->status !== 'active' || strtolower($target->role ?? 'user') === 'admin') {
            return response()->json(['status' => 'error', 'message' => 'Choose an active non-admin user.'], 422);
        }

        $todo = Todo::findOrFail($id);
        $wasAssigned = DB::table('todo_user')
            ->where('todo_id', $todo->id)
            ->where('user_id', $actor->id)
            ->exists();
        if (!$wasAssigned && (int) $todo->user_id === (int) $actor->id) {
            DB::table('todo_user')->insertOrIgnore([
                'todo_id' => $todo->id,
                'user_id' => $actor->id,
                'status' => $todo->status ?: 'pending',
                'completed' => (bool) $todo->completed,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $wasAssigned = true;
        }
        if (!$wasAssigned) {
            return response()->json(['status' => 'error', 'message' => 'You can only reassign tasks currently assigned to you.'], 403);
        }

        if (DB::table('todo_user')->where('todo_id', $todo->id)->where('user_id', $target->id)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'This person is already assigned to the task.'], 422);
        }

        DB::transaction(function () use ($todo, $actor, $target): void {
            DB::table('todo_user')
                ->where('todo_id', $todo->id)
                ->where('user_id', $actor->id)
                ->delete();

            DB::table('todo_user')->insert([
                'todo_id' => $todo->id,
                'user_id' => $target->id,
                'status' => 'pending',
                'completed' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->recordAssignmentChanges($todo, [$actor->id], [$target->id], [
                'from_user_name' => $actor->name,
                'to_user_name' => $target->name,
            ]);

            $remainingAssignments = DB::table('todo_user')->where('todo_id', $todo->id)->get();
            $todo->user_id = $remainingAssignments->first()?->user_id;
            $todo->completed = $remainingAssignments->isNotEmpty()
                && $remainingAssignments->every(fn ($assignment) => (bool) $assignment->completed);
            $todo->status = $todo->completed
                ? 'completed'
                : ($remainingAssignments->contains(fn ($assignment) => $assignment->status === 'in_progress') ? 'in_progress' : 'pending');
            $todo->save();
        });

        return response()->json([
            'status' => 'success',
            'message' => "Task reassigned to {$target->name}.",
            'data' => [
                'id' => $todo->id,
                'title' => $todo->title,
                'due_date' => $todo->due_date?->format('Y-m-d'),
                'target_user_id' => $target->id,
                'target_user_name' => $target->name,
            ],
        ]);
    }

    /**
     * API: Delete a todo item (or detach for a specific user if assigned to multiple)
     */
    public function destroy(Request $request, $id)
    {
        $todo = Todo::with('users')->findOrFail($id);
        $authUser = auth()->user();
        $isAdmin = $this->isAdmin();

        $targetUserId = null;
        if ($request->filled('user_id')) {
            $targetUserId = (int) $request->input('user_id');
        } elseif (!$isAdmin && $authUser) {
            $targetUserId = (int) $authUser->id;
        }
        if (!$isAdmin && $targetUserId !== (int) $authUser->id) {
            abort(403);
        }

        // if ($this->hasIncompleteAssignments($todo)) {
        //     return response()->json([
        //         'status' => 'error',
        //         'message' => 'This task is in progress and cannot be deleted until it is completed.',
        //     ], 409);
        // }

        if ($targetUserId) {
            $detachedUser = $todo->users->firstWhere('id', $targetUserId);
            $isAssigned = $detachedUser || (int) $todo->user_id === $targetUserId;
            if (!$isAdmin && !$isAssigned) {
                abort(403);
            }
            if ($detachedUser) {
                $this->recordAssignmentChanges($todo, [$targetUserId], []);
            }
            // Detach this user from the task
            $todo->users()->detach($targetUserId);

            // If primary legacy user_id matches, reassign to another remaining user
            if ((int)$todo->user_id === $targetUserId) {
                $remainingUser = $todo->users()->first();
                $todo->user_id = $remainingUser ? $remainingUser->id : null;
                $todo->save();
            }

            $remainingCount = $todo->users()->count();

            // If other users are still assigned, DO NOT delete the task! Keep it for them!
            if ($remainingCount > 0) {
                // Update completion status based on remaining assigned users
                $allPivot = \Illuminate\Support\Facades\DB::table('todo_user')->where('todo_id', $todo->id)->get();
                if ($allPivot->isNotEmpty()) {
                    $allCompleted = $allPivot->every(fn($p) => (bool)$p->completed);
                    $hasInProgress = $allPivot->contains(fn($p) => $p->status === 'in_progress');
                    $todo->completed = $allCompleted;
                    $todo->status = $allCompleted ? 'completed' : ($hasInProgress ? 'in_progress' : 'pending');
                    $todo->save();
                }

                $todo->load(['users:id,name,email,role']);
                $assignedUsers = $todo->users->map(fn($u) => [
                    'id'        => $u->id,
                    'name'      => $u->name,
                    'email'     => $u->email,
                    'role'      => $u->role,
                    'status'    => strtolower($u->pivot->status ?: ($u->pivot->completed ? 'completed' : 'pending')),
                    'completed' => (bool) ($u->pivot->completed || $u->pivot->status === 'completed'),
                ])->values()->all();

                $userStatuses = [];
                foreach ($assignedUsers as $au) {
                    $userStatuses[$au['id']] = [
                        'status'    => $au['status'],
                        'completed' => $au['completed'],
                    ];
                }

                $names = array_column($assignedUsers, 'name');

                return response()->json([
                    'status'         => 'success',
                    'action'         => 'detached',
                    'message'        => 'Task removed for this user',
                    'remainingCount' => $remainingCount,
                    'data'           => [
                        'id'             => $todo->id,
                        'title'          => $todo->title,
                        'completed'      => (bool) $todo->completed,
                        'status'         => $todo->status,
                        'user_id'        => $todo->user_id,
                        'user_ids'       => array_column($assignedUsers, 'id'),
                        'assigned_users' => $assignedUsers,
                        'user_statuses'  => $userStatuses,
                        'userName'       => !empty($names) ? implode(', ', $names) : 'Unassigned',
                    ],
                ]);
            } else {
                // No remaining users assigned, delete the orphaned task
                $this->deleteTodoAttachments($todo);
                $todo->delete();

                return response()->json([
                    'status'  => 'success',
                    'action'  => 'deleted',
                    'message' => 'Task deleted successfully',
                ]);
            }
        }

        // Global delete (when no user_id is passed and requested by admin)
        $this->deleteTodoAttachments($todo);
        $todo->delete();

        return response()->json([
            'status'  => 'success',
            'action'  => 'deleted',
            'message' => 'Task deleted successfully',
        ]);
    }
}
