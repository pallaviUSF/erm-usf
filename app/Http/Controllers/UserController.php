<?php

namespace App\Http\Controllers;

use App\Http\Requests\Api\ChangePasswordRequest;
use App\Http\Requests\Api\StoreUserRequest;
use App\Http\Requests\Api\UpdateProfileRequest;
use App\Http\Requests\Api\UpdateUserRequest;
use App\Models\Folder;
use App\Models\FolderFile;
use App\Models\FolderSubfolder;
use App\Models\Todo;
use App\Models\TodoHistory;
use App\Models\User;
use App\Repositories\UserInterface;
use App\Services\SecurityValidator;
use App\Services\UserPasswordSetupService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class UserController extends Controller
{
    public function __construct(
        protected UserInterface $userRepository,
        protected UserPasswordSetupService $passwordSetup
    ) {}

    /**
     * API: List users with optional role, status, search, and sort filters
     */
    public function apiIndex(Request $request)
    {
        $filters = [
            'search'     => $request->input('search'),
            'status'     => $request->input('status'),
            'sort'       => $request->input('sort', 'date_desc'),
            'verified'   => $request->input('verified'),
            'with_files' => $request->input('with_files'),
        ];

        $users = $this->userRepository->paginate($filters, $this->perPage($request))
            ->through(fn ($user) => $user->loadCount(['folders', 'files']));

        $search = trim((string) $request->input('search', ''));
        if ($search !== '' && $users->isNotEmpty()) {
            $userIds = $users->getCollection()->pluck('id');
            $matchingFolders = Folder::whereIn('user_id', $userIds)
                ->where('name', 'like', "%{$search}%")
                ->get(['id', 'user_id', 'name'])
                ->groupBy('user_id');

            $matchingFiles = FolderFile::whereIn('user_id', $userIds)
                ->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('sub_folder', 'like', "%{$search}%")
                        ->orWhere('type', 'like', "%{$search}%")
                        ->orWhere('admin_note', 'like', "%{$search}%");
                })
                ->with('folder:id,name')
                ->get(['id', 'user_id', 'folder_id', 'name', 'sub_folder', 'type', 'size', 'uploaded_by', 'url', 'admin_note'])
                ->groupBy('user_id');

            $matchingSubfolders = FolderSubfolder::whereHas('folder', fn ($query) => $query->whereIn('user_id', $userIds))
                ->where('name', 'like', "%{$search}%")
                ->with('folder:id,user_id,name')
                ->get(['id', 'folder_id', 'name'])
                ->groupBy(fn ($subfolder) => $subfolder->folder->user_id);

            $users->getCollection()->each(function ($user) use ($matchingFolders, $matchingFiles, $matchingSubfolders): void {
                $user->setRelation('folders', $matchingFolders->get($user->id, collect())->values());
                $user->setRelation('files', $matchingFiles->get($user->id, collect())->map(fn (FolderFile $file) => [
                    'id' => $file->id,
                    'folder_id' => $file->folder_id,
                    'folder_name' => $file->folder?->name,
                    'name' => $file->name,
                    'sub_folder' => $file->sub_folder,
                    'subFolder' => $file->sub_folder,
                    'type' => $file->type,
                    'size' => $file->size,
                    'uploadedBy' => $file->uploaded_by,
                    'admin_note' => $file->admin_note,
                    'url' => $file->url,
                ])->values());
                $user->setAttribute('subfolders', $matchingSubfolders->get($user->id, collect())->map(fn ($subfolder) => [
                    'id' => $subfolder->id,
                    'folder_id' => $subfolder->folder_id,
                    'folder_name' => $subfolder->folder?->name,
                    'name' => $subfolder->name,
                ])->values());
            });
        }

        return $this->successResponse('Users retrieved successfully.', [
            'data' => $users->items(),
            'pagination' => $this->paginationData($users),
            'counts' => $this->userRepository->statusCounts($filters),
        ]);
    }

    /**
     * API: Create a new user
     */
    public function apiStore(StoreUserRequest $request)
    {
        $validated = $request->validated();
        $uploadedPhoto = $validated['profile_photo'] ?? null;
        unset($validated['profile_photo']);

        if ($uploadedPhoto) {
            $photoPath = $uploadedPhoto->store('profile-photos', 'public');
            if (!$photoPath) {
                return $this->failureResponse('Unable to save profile photo. Please try again.', 500);
            }
            $validated['profile_photo_path'] = $photoPath;
        }

        $user = $this->userRepository->create($validated);

        try {
            $this->passwordSetup->sendSetupLink($user);
        } catch (TransportExceptionInterface $exception) {
            Log::error('Failed to send new user password setup email.', [
                'user_id' => $user->id,
                'exception' => $exception,
            ]);

            return $this->failureResponse(
                'User was created, but the password setup email could not be sent. Check mail configuration and ask the user to request a password reset.',
                500,
                [
                    'user_created' => true,
                    'user_id' => $user->id,
                ]
            );
        }

        return $this->successResponse('User created successfully. A password setup link has been emailed to the user.', [
            'data'    => $user,
            'password_setup_email_sent' => true,
        ], 201);
    }

    /**
     * API: Get single user details
     */
    public function apiShow($id)
    {
        $user = $this->userRepository->findById($id);

        if (!$user) {
            return $this->failureResponse('User not found', 404);
        }

        // Decrypt plain password for admin viewing.
        // Read raw value directly from attributes (plain_password is in $hidden, so toArray() excludes it).
        $plainPassword = null;
        $rawEncrypted = $user->getAttributes()['plain_password'] ?? null;
        if ($rawEncrypted) {
            try {
                $plainPassword = Crypt::decryptString($rawEncrypted);
            } catch (\Exception $e) {
                $plainPassword = null;
            }
        }

        // toArray() respects $hidden — plain_password is NOT exposed. Only send the decrypted value.
        $userData = $user->toArray();
        $userData['plain_password_decrypted'] = $plainPassword;

        return $this->successResponse('User retrieved successfully.', [
            'data' => $userData,
        ]);
    }

    public function showProfilePhoto($id)
    {
        $user = User::findOrFail($id);
        abort_unless($user->profile_photo_path, 404);

        $disk = Storage::disk('public');
        abort_unless($disk->exists($user->profile_photo_path), 404);

        $mimeType = $disk->mimeType($user->profile_photo_path);
        abort_unless(is_string($mimeType) && str_starts_with($mimeType, 'image/'), 404);

        return $disk->response($user->profile_photo_path, basename($user->profile_photo_path), [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    /**
     * API: Update user
     */
    public function apiUpdate(UpdateUserRequest $request, $id)
    {
        $validated = $request->validated();
        $uploadedPhoto = $validated['profile_photo'] ?? null;
        unset($validated['profile_photo']);
        $existingUser = $this->userRepository->findById($id);
        if (!$existingUser) {
            return $this->failureResponse('User not found', 404);
        }
        $previousPhotoPath = $existingUser->profile_photo_path;

        if ($uploadedPhoto) {
            $photoPath = $uploadedPhoto->store('profile-photos', 'public');
            if (!$photoPath) {
                return $this->failureResponse('Unable to save profile photo. Please try again.', 500);
            }
            $validated['profile_photo_path'] = $photoPath;
        }

        $user = $this->userRepository->update($id, $validated);
        if ($uploadedPhoto && $previousPhotoPath) {
            Storage::disk('public')->delete($previousPhotoPath);
        }

        return $this->successResponse('User Updated Successfully', [
            'data'    => $user,
        ]);
    }

    /**
     * API: Delete user
     */
    public function apiDestroy($id)
    {
        $this->userRepository->delete($id);

        return $this->successResponse('User deleted successfully');
    }

    /**
     * API: Toggle user active / inactive status
     */
    public function apiToggleStatus(Request $request, $id)
    {
        $explicitStatus = $request->input('status');
        $user = $this->userRepository->toggleStatus($id, $explicitStatus);

        return $this->successResponse("User status updated to " . ucfirst($user->status), [
            'data'    => $user,
        ]);
    }

    /**
     * API: Toggle user email verification status (Admin action)
     */
    public function apiToggleVerify($id)
    {
        $user = $this->userRepository->toggleEmailVerification($id);

        return $this->successResponse(
            $user->email_verified_at ? 'User marked as email verified.' : 'User email verification removed.',
            [
            'data'    => [
                'id'                => $user->id,
                'email_verified_at' => $user->email_verified_at ? $user->email_verified_at->toIso8601String() : null,
                'is_verified'       => !is_null($user->email_verified_at),
            ],
            ]
        );
    }

    /**
     * Inertia View: Dashboard with live database statistics & recent users
     */
    public function dashboardApi(Request $request)
    {
        $validated = $request->validate([
            'period' => ['sometimes', 'string', Rule::in(['7days', '30days', '90days', 'alltime', 'custom'])],
            'from_date' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to_date' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);
        $period = $validated['period'] ?? '30days';
        [$from, $to] = $this->dashboardDateRange($period, $validated);
        $user = $request->user();
        $userTodoQuery = Todo::where(function ($query) use ($user) {
            $query->where('user_id', $user->id)
                ->orWhereHas('users', fn ($users) => $users->where('users.id', $user->id));
        });
        $userFoldersQuery = Folder::where('user_id', $user->id);
        $userFilesQuery = FolderFile::where('user_id', $user->id);

        $countTasksByStatus = function (string $status) use ($userTodoQuery, $user): int {
            $query = clone $userTodoQuery;
            $query->where(function ($statusQuery) use ($status, $user) {
                $statusQuery->whereExists(function ($pivotQuery) use ($status, $user) {
                    $pivotQuery->selectRaw('1')
                        ->from('todo_user')
                        ->whereColumn('todo_user.todo_id', 'todos.id')
                        ->where('todo_user.user_id', $user->id);
                    $this->applyTodoStatusFilter($pivotQuery, 'todo_user', $status);
                })->orWhere(function ($legacyQuery) use ($status, $user) {
                    $legacyQuery->where('todos.user_id', $user->id)
                        ->whereNotExists(function ($pivotQuery) use ($user) {
                            $pivotQuery->selectRaw('1')
                                ->from('todo_user')
                                ->whereColumn('todo_user.todo_id', 'todos.id')
                                ->where('todo_user.user_id', $user->id);
                        });
                    $this->applyTodoStatusFilter($legacyQuery, 'todos', $status);
                });
            });

            return $query->count();
        };

        $taskCounts = [
            'total' => (clone $userTodoQuery)->count(),
            'pending' => $countTasksByStatus('pending'),
            'in_progress' => $countTasksByStatus('in_progress'),
            'completed' => $countTasksByStatus('completed'),
        ];

        $tasks = (clone $userTodoQuery)
            ->with(['users' => fn ($users) => $users->where('users.id', $user->id)])
            ->orderByDesc('created_at')
            ->paginate(min(max($request->integer('task_per_page', 20), 1), 100), ['*'], 'task_page');
        $tasks->through(function (Todo $todo) use ($user) {
            $assignment = $todo->users->first();
            $status = strtolower($assignment
                ? ($assignment->pivot->status ?: ($assignment->pivot->completed ? 'completed' : 'pending'))
                : ($todo->status ?: ($todo->completed ? 'completed' : 'pending')));
            if ($status === 'inprogress') {
                $status = 'in_progress';
            }

            return [
                'id' => $todo->id,
                'title' => $todo->title,
                'status' => $status,
                'completed' => $assignment
                    ? (bool) ($assignment->pivot->completed || $assignment->pivot->status === 'completed')
                    : (bool) ($todo->completed || $status === 'completed'),
                'created_at' => $todo->created_at?->format('d/m/Y h:i A') ?? '',
                'due_date' => $todo->due_date?->format('Y-m-d'),
            ];
        });

        $folders = Folder::where('user_id', $user->id)
            ->withCount('files')
            ->orderBy('name')
            ->paginate(min(max($request->integer('folder_per_page', 20), 1), 100), ['*'], 'folder_page');
        $folderData = $folders->getCollection()->map(fn (Folder $folder) => [
            'id' => $folder->id,
            'name' => $folder->name,
            'fileCount' => $folder->files_count,
        ])->values();

        $recentFiles = FolderFile::where('user_id', $user->id)
            ->with('folder:id,name')
            ->orderByDesc('created_at')
            ->limit(8)
            ->get()
            ->map(fn (FolderFile $file) => [
                'id' => $file->id,
                'name' => $file->name,
                'folderName' => $file->folder?->name ?? 'General',
                'subFolder' => $file->sub_folder ?: 'Root',
                'type' => $file->type ?: 'doc',
                'size' => $file->size ?: '512 KB',
                'uploadedAt' => $file->uploaded_at ?: ($file->created_at?->format('d/m/Y h:i A') ?? ''),
                'viewUrl' => url("/api/v1/files/{$file->id}/view"),
            ])->values();

        $subfolders = FolderFile::where('user_id', $user->id)
            ->whereNotNull('sub_folder')
            ->where('sub_folder', '!=', '')
            ->distinct()
            ->orderBy('sub_folder')
            ->limit(100)
            ->pluck('sub_folder')
            ->values();

        $firstName = $user->first_name ?: ($user->name ? explode(' ', $user->name)[0] : '');
        $lastName = $user->last_name ?: ($user->name && count(explode(' ', $user->name)) > 1
            ? implode(' ', array_slice(explode(' ', $user->name), 1))
            : '');

        $activity = $this->dashboardActivitySeries($from, $to, [
            'todos' => $userTodoQuery,
            'folders' => $userFoldersQuery,
            'files' => $userFilesQuery,
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'stats' => [
                    'tasks' => $taskCounts,
                    'files' => FolderFile::where('user_id', $user->id)->count(),
                    'folders' => (clone $folders)->total(),
                ],
                'filters' => [
                    'period' => $period,
                    'from_date' => $from?->toDateString(),
                    'to_date' => $to?->toDateString(),
                ],
                'activity' => $activity,
                'graph' => $this->dashboardGraphData($activity, [
                    ['key' => 'todos', 'label' => 'Todos', 'color' => '#B31942'],
                    ['key' => 'folders', 'label' => 'Folders', 'color' => '#159A8C'],
                    ['key' => 'files', 'label' => 'Files', 'color' => '#E59B24'],
                ]),
                'tasks' => [
                    'data' => $tasks->items(),
                    'pagination' => $this->paginationData($tasks),
                ],
                'folders' => [
                    'data' => $folderData,
                    'pagination' => $this->paginationData($folders),
                ],
                'recent_files' => $recentFiles,
                'sub_folders' => $subfolders,
                'profile' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'email' => $user->email,
                    'profile_photo_url' => $user->profile_photo_url,
                    'country_code' => $user->country_code ?: '+1',
                    'phone' => $user->phone,
                    'city' => $user->city,
                    'country' => $user->country,
                    'email_verified_at' => $user->email_verified_at?->toISOString(),
                    'is_verified' => !is_null($user->email_verified_at),
                    'last_login_at' => $user->last_login_at?->format('d/m/Y h:i A') ?? 'Never',
                ],
            ],
        ]);
    }

    public function adminDashboardApi(Request $request)
    {
        $validated = $request->validate([
            'period' => ['sometimes', 'string', Rule::in(['7days', '30days', '90days', 'alltime', 'custom'])],
            'from_date' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to_date' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);
        $period = $validated['period'] ?? '7days';
        [$from, $to] = $this->dashboardDateRange($period, $validated);

        $applyDateRange = static function ($query, string $column = 'created_at') use ($from, $to) {
            if ($from && $to) {
                $query->whereBetween($column, [$from, $to]);
            }

            return $query;
        };

        $usersQuery = $applyDateRange(User::query());
        $filesQuery = $applyDateRange(FolderFile::query());
        $foldersQuery = $applyDateRange(Folder::query());
        $todosQuery = $applyDateRange(Todo::query());
        $newUsersCount = (clone $usersQuery)->count();
        $filesCount = (clone $filesQuery)->count();
        $foldersCount = (clone $foldersQuery)->count();
        $todosCount = (clone $todosQuery)->count();
        $totalUsers = User::count();
        $totalFiles = FolderFile::count();
        $totalFolders = Folder::count();
        $totalTodos = Todo::count();
        if ($period === 'alltime' && $totalFiles === 0) {
            $totalFiles = (int) User::sum('total_files');
        }

        $recentUsers = $applyDateRange(User::query())
            ->orderByDesc('created_at')
            ->limit(8)
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role ?? 'user',
                'status' => $user->status ?? 'active',
                'profile_photo_url' => $user->profile_photo_url,
                'date' => $user->created_at?->format('d/m/Y h:i A') ?? '-',
                'registerDate' => $user->created_at?->format('d/m/Y h:i A') ?? '-',
                'lastLogin' => $user->last_login_at?->format('d/m/Y h:i A') ?? 'Never',
            ])->values();

        $recentUploads = $applyDateRange(FolderFile::with('user'))
            ->orderByDesc('created_at')
            ->limit(6)
            ->get()
            ->map(fn (FolderFile $file) => [
                'id' => $file->id,
                'title' => $file->name,
                'date' => $file->uploaded_at ?: ($file->created_at?->format('d/m/Y h:i A') ?? 'Today'),
                'uploadedBy' => $file->uploaded_by ?: ($file->user?->name ?? 'User'),
                'done' => !empty($file->admin_note),
            ])->values();

        $recentTodos = $applyDateRange(Todo::with(['user:id,name', 'users:id,name']))
            ->orderByDesc('created_at')
            ->limit(7)
            ->get()
            ->map(function (Todo $todo) {
                $names = $todo->users->pluck('name')->all();
                if (empty($names) && $todo->user) {
                    $names = [$todo->user->name];
                }
                $status = strtolower($todo->status ?: ($todo->completed ? 'completed' : 'pending'));
                if ($status === 'inprogress') {
                    $status = 'in_progress';
                }

                return [
                    'id' => $todo->id,
                    'text' => $todo->title,
                    'status' => ucfirst(str_replace('_', ' ', $status)),
                    'completed' => (bool) ($todo->completed || $status === 'completed'),
                    'userName' => $names ? implode(', ', $names) : 'Unassigned',
                    'due_date' => $todo->due_date?->format('Y-m-d'),
                ];
            })->values();

        $activity = $this->dashboardActivitySeries($from, $to, [
            'users' => User::query(),
            'todos' => Todo::query(),
            'folders' => Folder::query(),
            'files' => FolderFile::query(),
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'filters' => [
                    'period' => $period,
                    'from_date' => $from?->toDateString(),
                    'to_date' => $to?->toDateString(),
                ],
                'stats' => [
                    'newUsers' => $period === 'alltime' ? $totalUsers : $newUsersCount,
                    'files' => $period === 'alltime' ? $totalFiles : $filesCount,
                    'folders' => $period === 'alltime' ? $totalFolders : $foldersCount,
                    'todos' => $period === 'alltime' ? $totalTodos : $todosCount,
                    'consultants' => $applyDateRange(User::where('role', 'consultant'))->count(),
                    'promoters' => $applyDateRange(User::where('role', 'promoter'))->count(),
                    'totalUsers' => $totalUsers,
                    'totalFiles' => $totalFiles,
                    'totalFolders' => $totalFolders,
                    'totalTodos' => $totalTodos,
                ],
                'activity' => $activity,
                'graph' => $this->dashboardGraphData($activity, [
                    ['key' => 'users', 'label' => 'Users', 'color' => '#0A3161'],
                    ['key' => 'todos', 'label' => 'Todos', 'color' => '#B31942'],
                    ['key' => 'folders', 'label' => 'Folders', 'color' => '#159A8C'],
                    ['key' => 'files', 'label' => 'Files', 'color' => '#E59B24'],
                ]),
                'recent_users' => $recentUsers,
                'recent_uploads' => $recentUploads,
                'recent_todos' => $recentTodos,
            ],
        ]);
    }

    private function dashboardDateRange(string $period, array $validated): array
    {
        if ($period === 'custom') {
            return [
                Carbon::createFromFormat('Y-m-d', $validated['from_date'])->startOfDay(),
                Carbon::createFromFormat('Y-m-d', $validated['to_date'])->endOfDay(),
            ];
        }

        if ($period === 'alltime') {
            return [null, null];
        }

        $days = ['7days' => 7, '30days' => 30, '90days' => 90][$period];

        return [now()->subDays($days - 1)->startOfDay(), now()->endOfDay()];
    }

    private function dashboardGraphData(array $activity, array $metrics): array
    {
        return [
            'labels' => array_column($activity, 'date'),
            'datasets' => array_map(function (array $metric) use ($activity) {
                return [
                    'key' => $metric['key'],
                    'label' => $metric['label'],
                    'data' => array_map(
                        fn (array $point) => (int) ($point[$metric['key']] ?? 0),
                        $activity
                    ),
                    'borderColor' => $metric['color'],
                    'backgroundColor' => $metric['color'].'22',
                ];
            }, $metrics),
        ];
    }

    private function dashboardActivitySeries(?Carbon $from, ?Carbon $to, array $queries): array
    {
        $end = ($to ?? now())->copy()->endOfDay();
        $start = $from?->copy()->startOfDay();

        if (!$start) {
            $earliestDate = collect($queries)
                ->map(fn ($query) => (clone $query)->min('created_at'))
                ->filter()
                ->min();
            $start = $earliestDate ? Carbon::parse($earliestDate)->startOfDay() : $end->copy()->startOfDay();
        }

        $days = $start->diffInDays($end);
        $unit = $days <= 90 ? 'day' : ($days <= 3650 ? 'month' : 'year');
        $bucketDate = static function (Carbon $date) use ($unit): string {
            if ($unit === 'day') {
                return $date->toDateString();
            }
            if ($unit === 'month') {
                return $date->format('Y-m');
            }

            return $date->format('Y');
        };

        $counts = [];
        foreach ($queries as $metric => $query) {
            $dailyCounts = (clone $query)
                ->whereBetween('created_at', [$start, $end])
                ->selectRaw('DATE(created_at) as activity_date, COUNT(*) as total')
                ->groupByRaw('DATE(created_at)')
                ->get();

            foreach ($dailyCounts as $dailyCount) {
                $key = $bucketDate(Carbon::parse($dailyCount->activity_date));
                $counts[$key][$metric] = (int) $dailyCount->total;
            }
        }

        $series = [];
        $cursor = $unit === 'year'
            ? $start->copy()->startOfYear()
            : ($unit === 'month' ? $start->copy()->startOfMonth() : $start->copy());
        while ($cursor <= $end) {
            $key = $bucketDate($cursor);
            $point = ['date' => $key];
            foreach (array_keys($queries) as $metric) {
                $point[$metric] = $counts[$key][$metric] ?? 0;
            }
            $series[] = $point;

            if ($unit === 'year') {
                $cursor->addYear();
            } elseif ($unit === 'month') {
                $cursor->addMonth();
            } else {
                $cursor->addDay();
            }
        }

        return $series;
    }

    public function dashboardPage()
    {
        $authUser = auth()->user();

        // If regular user (non-admin), render dedicated User Dashboard
        if (!$authUser || strtolower($authUser->role ?? 'user') !== 'admin') {
            return $this->userDashboardPage($authUser);
        }

        $totalUsers = User::count();

        $newUsersCount = User::where('created_at', '>=', now()->subDays(7))->count();
        $consultantsCount = User::where('role', 'consultant')->count();
        $promotersCount = User::where('role', 'promoter')->count();

        // Dynamic file count directly from database
        $actualFolderFiles = FolderFile::count();
        $totalFiles = $actualFolderFiles > 0 ? $actualFolderFiles : (int) User::sum('total_files');

        // Real timeframe statistics queried directly from the database
        $timeframeStats = [
            '7days' => [
                'newUsers'    => User::where('created_at', '>=', now()->subDays(7))->count(),
                'files'       => FolderFile::where('created_at', '>=', now()->subDays(7))->count() ?: (int) User::where('created_at', '>=', now()->subDays(7))->sum('total_files'),
                'consultants' => User::where('role', 'consultant')->where('created_at', '>=', now()->subDays(7))->count(),
                'promoters'   => User::where('role', 'promoter')->where('created_at', '>=', now()->subDays(7))->count(),
            ],
            '30days' => [
                'newUsers'    => User::where('created_at', '>=', now()->subDays(30))->count(),
                'files'       => FolderFile::where('created_at', '>=', now()->subDays(30))->count() ?: (int) User::where('created_at', '>=', now()->subDays(30))->sum('total_files'),
                'consultants' => User::where('role', 'consultant')->where('created_at', '>=', now()->subDays(30))->count(),
                'promoters'   => User::where('role', 'promoter')->where('created_at', '>=', now()->subDays(30))->count(),
            ],
            '90days' => [
                'newUsers'    => User::where('created_at', '>=', now()->subDays(90))->count(),
                'files'       => FolderFile::where('created_at', '>=', now()->subDays(90))->count() ?: (int) User::where('created_at', '>=', now()->subDays(90))->sum('total_files'),
                'consultants' => User::where('role', 'consultant')->where('created_at', '>=', now()->subDays(90))->count(),
                'promoters'   => User::where('role', 'promoter')->where('created_at', '>=', now()->subDays(90))->count(),
            ],
            'alltime' => [
                'newUsers'    => $totalUsers,
                'files'       => $totalFiles,
                'consultants' => $consultantsCount,
                'promoters'   => $promotersCount,
            ],
        ];

        $recentUsers = User::orderBy('created_at', 'desc')->take(8)->get()->map(function ($u) {
            return [
                'id'         => $u->id,
                'name'       => $u->name,
                'email'      => $u->email,
                'role'       => $u->role ?? 'user',
                'status'     => $u->status ?? 'active',
                'date'       => $u->created_at ? $u->created_at->format('d/m/Y h:i A') : '-',
                'registerDate' => $u->created_at ? $u->created_at->format('d/m/Y h:i A') : '-',
                'lastLogin'  => $u->last_login_at ? $u->last_login_at->format('d/m/Y h:i A') : 'Never',
            ];
        })->values();

        // Dynamic uploads queried from DB
        $recentUploads = FolderFile::with('user')->orderBy('created_at', 'desc')->take(6)->get()->map(function ($f) {
            return [
                'id'         => $f->id,
                'title'      => $f->name,
                'date'       => $f->uploaded_at ?: ($f->created_at ? $f->created_at->format('d/m/Y h:i A') : 'Today'),
                'uploadedBy' => $f->uploaded_by ?: ($f->user ? $f->user->name : 'User'),
                'done'       => !empty($f->admin_note),
            ];
        })->values();

        // Authenticated user's specific tasks
        $authUser = auth()->user();
        $userTodosPaginator = $authUser ? Todo::where(function ($q) use ($authUser) {
            $q->where('user_id', $authUser->id)
              ->orWhereHas('users', fn($uq) => $uq->where('users.id', $authUser->id));
        })->orderBy('created_at', 'desc')->paginate(8) : null;
        $userTodos = $userTodosPaginator ? collect($userTodosPaginator->items())->map(function ($t) {
            $effectiveStatus = strtolower($t->status ?: ($t->completed ? 'completed' : 'pending'));
            if ($effectiveStatus === 'inprogress') $effectiveStatus = 'in_progress';

            return [
                'id'        => $t->id,
                'text'      => $t->title,
                'status'    => ucfirst(str_replace('_', ' ', $effectiveStatus)),
                'completed' => (bool) ($t->completed || $effectiveStatus === 'completed'),
                'due_date'  => $t->due_date?->format('Y-m-d'),
            ];
        })->values() : collect();

        // Dynamic todos from DB
        $recentTodos = Todo::with(['user:id,name', 'users:id,name'])->orderBy('created_at', 'desc')->take(7)->get()->map(function ($t) {
            $names = $t->users->pluck('name')->all();
            if (empty($names) && $t->user) {
                $names = [$t->user->name];
            }
            $effectiveStatus = strtolower($t->status ?: ($t->completed ? 'completed' : 'pending'));
            if ($effectiveStatus === 'inprogress') $effectiveStatus = 'in_progress';

            return [
                'id'        => $t->id,
                'text'      => $t->title,
                'status'    => ucfirst(str_replace('_', ' ', $effectiveStatus)),
                'completed' => (bool) ($t->completed || $effectiveStatus === 'completed'),
                'userName'  => !empty($names) ? implode(', ', $names) : 'Unassigned',
                'due_date'  => $t->due_date?->format('Y-m-d'),
            ];
        })->values();

        return Inertia::render('Dashboard', [
            'totalUsersCount' => $totalUsers,
            'totalFilesCount' => $totalFiles,
            'recentUsersList' => $recentUsers,
            'recentUploads'   => $recentUploads,
            'recentTodos'     => $recentTodos,
            'userTodos'       => $userTodos,
            'userTodosPagination' => $userTodosPaginator ? $this->paginationData($userTodosPaginator) : null,
            'liveStats'       => [
                'newUsers'    => $newUsersCount,
                'files'       => $totalFiles,
                'consultants' => $consultantsCount,
                'promoters'   => $promotersCount,
            ],
            'timeframeStats'  => $timeframeStats,
        ]);
    }

    /**
     * Inertia View: Manage Users Screen (Admin only)
     */
    public function manageUsersPage()
    {
        $authUser = auth()->user();
        if (!$authUser || strtolower($authUser->role ?? 'user') !== 'admin') {
            return redirect('/dashboard');
        }

        $users = $this->userRepository->paginate([], 6);
        return Inertia::render('Users/Index', [
            'initialUsers' => $users->items(),
            'usersPagination' => $this->paginationData($users),
            'userCounts' => $this->userRepository->statusCounts(),
        ]);
    }

    /**
     * Inertia View: Users Directory / Folders Page (Admin only)
     */
    public function usersDirectoryPage(Request $request)
    {
        $authUser = auth()->user();
        if (!$authUser || strtolower($authUser->role ?? 'user') !== 'admin') {
            return redirect('/my-folders');
        }

        if ($request->has('file') || $request->has('userId') || $request->has('clientId')) {
            $userId = $request->input('userId') ?? $request->input('clientId');
            $user = $userId ? $this->userRepository->findById($userId) : User::first();
            if (!$user) {
                $user = User::first();
            }

            $foldersPaginator = Folder::where('user_id', $user->id)
                ->withCount('files')
                ->orderBy('name')
                ->paginate(6);
            $folders = $foldersPaginator->getCollection()
                ->map(fn($f) => [
                    'id'        => $f->id,
                    'name'      => $f->name,
                    'fileCount' => $f->files_count,
                ]);

            $filesMap = [];
            foreach ($folders as $f) {
                $filesMap[$f['id']] = [];
            }

            $todosPaginator = Todo::where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->orWhereHas('users', fn($uq) => $uq->where('users.id', $user->id));
                })
                ->with(['users:id,name,email,role', 'attachments'])
                ->orderBy('created_at', 'desc')
                ->paginate(20)
                ->withQueryString();
            $userTodos = collect($todosPaginator->items())
                ->map(function ($t) use ($user) {
                    $effectiveStatus = strtolower($t->status ?: ($t->completed ? 'completed' : 'pending'));
                    if ($effectiveStatus === 'inprogress') $effectiveStatus = 'in_progress';

                    return [
                        'id'             => $t->id,
                        'user_id'        => $t->user_id,
                        'title'          => $t->title,
                        'completed'      => (bool) ($t->completed || $effectiveStatus === 'completed'),
                        'status'         => $effectiveStatus,
                        'due_date'       => $t->due_date?->format('Y-m-d'),
                        'userName'       => $user->name,
                        'user_ids'       => $t->users->pluck('id')->all(),
                        'assigned_users' => $t->users->map(fn($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role])->all(),
                        'attachments'    => $t->attachments->map(fn($attachment) => [
                            'id' => $attachment->id,
                            'name' => $attachment->original_name,
                            'mime_type' => $attachment->mime_type,
                            'size' => $attachment->size,
                            'url' => url("/api/v1/todos/{$t->id}/attachments/{$attachment->id}"),
                        ])->values()->all(),
                    ];
                });

            $existingSubFolders = FolderFile::where('user_id', $user->id)
                ->whereNotNull('sub_folder')
                ->where('sub_folder', '!=', '')
                ->distinct()
                ->orderBy('sub_folder')
                ->limit(100)
                ->pluck('sub_folder')
                ->values();

            return Inertia::render('Clients/Folders', [
                'user'              => $user,
                'client'            => $user,
                'initialFolders'    => $folders,
                'initialFilesMap'   => $filesMap,
                'initialTodos'      => $userTodos,
                'initialSubFolders' => $existingSubFolders,
                'foldersPagination' => $this->paginationData($foldersPaginator),
                'todosPagination' => $this->paginationData($todosPaginator),
            ]);
        }

        $filters = [
            'search'     => $request->input('search'),
            'role'       => $request->input('role'),
            'status'     => $request->input('status'),
            'sort'       => $request->input('sort', 'date_desc'),
            'verified'   => $request->input('verified'),
            'with_files' => $request->input('with_files'),
        ];

        $usersPaginator = $this->userRepository->paginate($filters, $this->perPage($request))
            ->through(fn ($user) => $user->loadCount(['folders', 'files']));

        $allUsers = collect($usersPaginator->items())->map(function ($u) {
            $regDate = $u->created_at ? $u->created_at->format('d/m/Y h:i A') : '-';

            return [
                'id'             => $u->id,
                'name'           => $u->name,
                'profile_photo_url' => $u->profile_photo_url,
                'first_name'     => $u->first_name,
                'last_name'      => $u->last_name,
                'email'          => $u->email,
                'role'           => $u->role ?? 'user',
                'status'         => $u->status ?? 'active',
                'is_verified'    => !is_null($u->email_verified_at),
                'email_verified_at' => $u->email_verified_at ? $u->email_verified_at->toISOString() : null,
                'country_code'   => $u->country_code ?: '+1',
                'phone'          => $u->phone,
                'pincode'        => $u->pincode ?: '',
                'city'           => $u->city,
                'total_files'    => (int) ($u->total_files ?? 0),
                'totalFiles'     => (int) ($u->total_files ?? 0),
                'folder_count'   => (int) $u->folders_count,
                'files_count'    => (int) $u->files_count,
                'files_modified' => (int) ($u->files_modified ?? 0),
                'filesModified'  => (int) ($u->files_modified ?? 0),
                'registerDate'   => $regDate,
                'lastLogin'      => $u->last_login_at ? $u->last_login_at->format('d/m/Y h:i A') : 'Never',
                'last_login_at'  => $u->last_login_at ? $u->last_login_at->toISOString() : null,
                'created_at'     => $u->created_at ? $u->created_at->toISOString() : null,
                'updated_at'     => $u->updated_at ? $u->updated_at->toISOString() : null,
                'folders'        => [],
                'files'          => [],
            ];
        })->values();

        $todosPaginator = Todo::with(['user:id,name', 'users:id,name,email,role', 'attachments'])
            ->orderBy('created_at', 'desc')
            ->paginate($this->perPage($request))
            ->withQueryString();
        $allTodos = collect($todosPaginator->items())
            ->map(function ($t) {
                $effectiveStatus = strtolower($t->status ?: ($t->completed ? 'completed' : 'pending'));
                if ($effectiveStatus === 'inprogress') $effectiveStatus = 'in_progress';

                $assigned = $t->users->map(fn($u) => [
                    'id'        => $u->id,
                    'name'      => $u->name,
                    'email'     => $u->email,
                    'role'      => $u->role,
                    'status'    => strtolower($u->pivot->status ?: ($u->pivot->completed ? 'completed' : 'pending')),
                    'completed' => (bool) ($u->pivot->completed || $u->pivot->status === 'completed'),
                ])->values()->all();

                if (empty($assigned) && $t->user) {
                    $assigned = [[
                        'id'        => $t->user->id,
                        'name'      => $t->user->name,
                        'email'     => $t->user->email,
                        'role'      => $t->user->role ?? 'user',
                        'status'    => $effectiveStatus,
                        'completed' => (bool) $t->completed,
                    ]];
                }

                $userStatuses = [];
                foreach ($assigned as $au) {
                    $userStatuses[$au['id']] = [
                        'status'    => $au['status'],
                        'completed' => $au['completed'],
                    ];
                }

                $names = array_column($assigned, 'name');

                return [
                    'id'             => $t->id,
                    'user_id'        => $assigned[0]['id'] ?? $t->user_id,
                    'user_ids'       => array_column($assigned, 'id'),
                    'assigned_users' => $assigned,
                    'user_statuses'  => $userStatuses,
                    'userName'       => !empty($names) ? implode(', ', $names) : 'Unassigned',
                    'title'          => $t->title,
                    'completed'      => (bool) ($t->completed || $effectiveStatus === 'completed'),
                    'status'         => $effectiveStatus,
                    'due_date'       => $t->due_date?->format('Y-m-d'),
                    'attachments'    => $t->attachments->map(fn($attachment) => [
                        'id' => $attachment->id,
                        'name' => $attachment->original_name,
                        'mime_type' => $attachment->mime_type,
                        'size' => $attachment->size,
                        'url' => url("/api/v1/todos/{$t->id}/attachments/{$attachment->id}"),
                    ])->values()->all(),
                ];
            })
            ->values();

        return Inertia::render('Clients/Index', [
            'initialUsers'   => $allUsers,
            'initialClients' => $allUsers,
            'totalCount'     => $usersPaginator->total(),
            'filters'        => $filters,
            'initialTodos'   => $allTodos,
            'usersPagination' => $this->paginationData($usersPaginator),
            'todosPagination' => $this->paginationData($todosPaginator),
        ]);
    }

    private function perPage(Request $request): int
    {
        return min(max($request->integer('per_page', 20), 1), 100);
    }

    private function paginationData($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }

    private function applyTodoStatusFilter($query, string $table, string $status): void
    {
        if ($status === 'pending') {
            $query->where(function ($statusQuery) use ($table) {
                $statusQuery->whereNull("{$table}.status")
                    ->orWhere("{$table}.status", 'pending');
            })->where("{$table}.completed", false);
        } elseif ($status === 'in_progress') {
            $query->whereIn("{$table}.status", ['in_progress', 'inprogress']);
        } else {
            $query->where(function ($statusQuery) use ($table) {
                $statusQuery->where("{$table}.status", 'completed')
                    ->orWhere("{$table}.completed", true);
            });
        }
    }

    /**
     * Dedicated User Dashboard: Task counts (pending, completed, inprogress), Todo list, Folders & files
     */
    private function userDashboardPage($authUser)
    {
        $userTodoQuery = Todo::where(function ($q) use ($authUser) {
            $q->where('user_id', $authUser->id)
              ->orWhereHas('users', fn($uq) => $uq->where('users.id', $authUser->id));
        });
        $userTodos = (clone $userTodoQuery)
            ->with(['users' => fn($uq) => $uq->where('users.id', $authUser->id)])
            ->orderBy('created_at', 'desc')
            ->paginate(20)
            ->withQueryString();

        $todosData = collect($userTodos->items())->map(function ($t) use ($authUser) {
            $pivotUser = $t->users->first();
            $effectiveStatus = $pivotUser
                ? strtolower($pivotUser->pivot->status ?: ($pivotUser->pivot->completed ? 'completed' : 'pending'))
                : strtolower($t->status ?: ($t->completed ? 'completed' : 'pending'));
            if ($effectiveStatus === 'inprogress') $effectiveStatus = 'in_progress';
            $isComp = $pivotUser ? (bool)($pivotUser->pivot->completed || $pivotUser->pivot->status === 'completed') : (bool)$t->completed;

            return [
                'id'        => $t->id,
                'title'     => $t->title,
                'status'    => $effectiveStatus,
                'completed' => $isComp,
                'date'      => $t->created_at ? $t->created_at->format('d/m/Y h:i A') : '',
                'due_date'  => $t->due_date?->format('Y-m-d'),
            ];
        })->values();

        $previousTasksPaginator = Todo::whereIn('id', TodoHistory::query()
                ->select('todo_id')
                ->where('affected_user_id', $authUser->id)
                ->where('event_type', 'unassigned')
                ->distinct())
            ->whereDoesntHave('users', fn ($query) => $query->where('users.id', $authUser->id))
            ->orderBy('updated_at', 'desc')
            ->paginate(20, ['id', 'title', 'created_at'], 'previous_page')
            ->withQueryString();
        $previousTasks = $previousTasksPaginator->getCollection()
            ->map(fn ($todo) => [
                'id' => $todo->id,
                'title' => $todo->title,
                'date' => $todo->created_at?->format('d/m/Y h:i A') ?? '',
            ])
            ->values();

        $countUserTasksByStatus = function (string $status) use ($userTodoQuery, $authUser): int {
            $query = clone $userTodoQuery;
            $query->where(function ($statusQuery) use ($status, $authUser) {
                $statusQuery->whereExists(function ($pivotQuery) use ($status, $authUser) {
                    $pivotQuery->selectRaw('1')
                        ->from('todo_user')
                        ->whereColumn('todo_user.todo_id', 'todos.id')
                        ->where('todo_user.user_id', $authUser->id);
                    $this->applyTodoStatusFilter($pivotQuery, 'todo_user', $status);
                })->orWhere(function ($legacyQuery) use ($status, $authUser) {
                    $legacyQuery->where('todos.user_id', $authUser->id)
                        ->whereNotExists(function ($pivotQuery) use ($authUser) {
                            $pivotQuery->selectRaw('1')
                                ->from('todo_user')
                                ->whereColumn('todo_user.todo_id', 'todos.id')
                                ->where('todo_user.user_id', $authUser->id);
                        });
                    $this->applyTodoStatusFilter($legacyQuery, 'todos', $status);
                });
            });

            return $query->count();
        };
        $taskCounts = [
            'total'       => (clone $userTodoQuery)->count(),
            'pending'     => $countUserTasksByStatus('pending'),
            'in_progress' => $countUserTasksByStatus('in_progress'),
            'completed'   => $countUserTasksByStatus('completed'),
        ];

        $foldersPaginator = Folder::where('user_id', $authUser->id)
            ->withCount('files')
            ->orderBy('name', 'asc')
            ->paginate(20);
        $folders = $foldersPaginator->getCollection()
            ->map(fn($f) => [
                'id'        => $f->id,
                'name'      => $f->name,
                'fileCount' => $f->files_count,
            ]);

        $recentFiles = FolderFile::where('user_id', $authUser->id)
            ->with('folder:id,name')
            ->orderBy('created_at', 'desc')
            ->take(8)
            ->get()
            ->map(fn($f) => [
                'id'         => $f->id,
                'name'       => $f->name,
                'folderName' => $f->folder ? $f->folder->name : 'General',
                'subFolder'  => $f->sub_folder ?: 'Root',
                'type'       => $f->type ?: 'doc',
                'size'       => $f->size ?: '512 KB',
                'uploadedAt' => $f->uploaded_at ?: ($f->created_at ? $f->created_at->format('d/m/Y h:i A') : ''),
                'url'        => $f->url,
            ])
            ->values();

        $totalFilesCount = FolderFile::where('user_id', $authUser->id)->count();

        $existingSubFolders = FolderFile::where('user_id', $authUser->id)
            ->whereNotNull('sub_folder')
            ->where('sub_folder', '!=', '')
            ->distinct()
            ->orderBy('sub_folder')
            ->limit(100)
            ->orderBy('sub_folder')
            ->limit(100)
            ->pluck('sub_folder')
            ->values();

        return Inertia::render('User/Dashboard', [
            'taskCounts'     => $taskCounts,
            'tasks'          => $todosData,
            'tasksPagination' => $this->paginationData($userTodos),
            'previousTasks'  => $previousTasks,
            'previousTasksPagination' => $this->paginationData($previousTasksPaginator),
            'delegationUsers' => User::where('id', '!=', $authUser->id)
                ->where('status', 'active')
                ->where('role', '!=', 'admin')
                ->orderBy('name')
                ->get(['id', 'name', 'email']),
            'folders'        => $folders,
            'foldersPagination' => $this->paginationData($foldersPaginator),
            'recentFiles'    => $recentFiles,
            'totalFiles'     => $totalFilesCount,
            'subFolders'     => $existingSubFolders,
            'userProfile'    => [
                'id'             => $authUser->id,
                'name'           => $authUser->name,
                'profile_photo_url' => $authUser->profile_photo_url,
                'first_name'     => $authUser->first_name ?: ($authUser->name ? explode(' ', $authUser->name)[0] : ''),
                'last_name'      => $authUser->last_name ?: ($authUser->name && count(explode(' ', $authUser->name)) > 1 ? implode(' ', array_slice(explode(' ', $authUser->name), 1)) : ''),
                'email'          => $authUser->email,
                'country_code'   => $authUser->country_code ?: '+1',
                'phone'          => $authUser->phone,
                'pincode'        => $authUser->pincode ?: '',
                'dob'            => $authUser->dob,
                'address'        => $authUser->address,
                'city'           => $authUser->city,
                'country'        => $authUser->country,
                'nationality'    => $authUser->nationality,
                'marital_status' => $authUser->marital_status,
                'insurance'      => $authUser->insurance,
                'desired_job'    => $authUser->desired_job,
                'email_verified_at' => $authUser->email_verified_at ? $authUser->email_verified_at->toISOString() : null,
                'is_verified'    => !is_null($authUser->email_verified_at),
                'last_login_at'  => $authUser->last_login_at ? $authUser->last_login_at->format('d/m/Y h:i A') : 'Never',
            ],
        ]);
    }

    /**
     * Dedicated My Folders & Files Page for authenticated user
     */
    public function myFoldersPage(Request $request)
    {
        $user = auth()->user();
        if (!$user) {
            return redirect('/login');
        }

        $foldersPaginator = Folder::where('user_id', $user->id)
            ->withCount('files')
            ->orderBy('name')
            ->paginate(min(max($request->integer('per_page', 6), 1), 100));
        $folders = $foldersPaginator->getCollection()
            ->map(fn($f) => [
                'id'        => $f->id,
                'name'      => $f->name,
                'fileCount' => $f->files_count,
            ]);

        $filesMap = [];
        foreach ($folders as $f) {
            $filesMap[$f['id']] = [];
        }

        $todosPaginator = Todo::where(function ($q) use ($user) {
                $q->where('user_id', $user->id)
                  ->orWhereHas('users', fn($uq) => $uq->where('users.id', $user->id));
            })
            ->with(['users:id,name,email,role', 'attachments'])
            ->orderBy('created_at', 'desc')
            ->paginate(20)
            ->withQueryString();
        $userTodos = collect($todosPaginator->items())
            ->map(function ($t) use ($user) {
                $effectiveStatus = strtolower($t->status ?: ($t->completed ? 'completed' : 'pending'));
                if ($effectiveStatus === 'inprogress') $effectiveStatus = 'in_progress';

                return [
                    'id'             => $t->id,
                    'user_id'        => $t->user_id,
                    'title'          => $t->title,
                    'completed'      => (bool) ($t->completed || $effectiveStatus === 'completed'),
                    'status'         => $effectiveStatus,
                    'due_date'       => $t->due_date?->format('Y-m-d'),
                    'userName'       => $user->name,
                    'user_ids'       => $t->users->pluck('id')->all(),
                    'assigned_users' => $t->users->map(fn($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role])->all(),
                    'attachments'    => $t->attachments->map(fn($attachment) => [
                        'id' => $attachment->id,
                        'name' => $attachment->original_name,
                        'mime_type' => $attachment->mime_type,
                        'size' => $attachment->size,
                        'url' => url("/api/v1/todos/{$t->id}/attachments/{$attachment->id}"),
                    ])->values()->all(),
                ];
            });

        $existingSubFolders = FolderFile::where('user_id', $user->id)
            ->whereNotNull('sub_folder')
            ->where('sub_folder', '!=', '')
            ->distinct()
            ->orderBy('sub_folder')
            ->limit(100)
            ->pluck('sub_folder')
            ->values();

        return Inertia::render('Clients/Folders', [
            'user'              => $user,
            'client'            => $user,
            'initialFolders'    => $folders,
            'initialFilesMap'   => $filesMap,
            'initialTodos'      => $userTodos,
            'initialSubFolders' => $existingSubFolders,
            'isUserView'        => true,
            'foldersPagination' => $this->paginationData($foldersPaginator),
            'todosPagination' => $this->paginationData($todosPaginator),
        ]);
    }

    /**
     * Inertia View: Profile Screen for authenticated user
     */
    public function profilePage()
    {
        $authUser = auth()->user();
        if (!$authUser) {
            return redirect('/login');
        }

        return Inertia::render('User/Profile', [
            'user' => [
                'id'             => $authUser->id,
                'name'           => $authUser->name,
                'profile_photo_url' => $authUser->profile_photo_url,
                'first_name'     => $authUser->first_name ?: ($authUser->name ? explode(' ', $authUser->name)[0] : ''),
                'last_name'      => $authUser->last_name ?: ($authUser->name && count(explode(' ', $authUser->name)) > 1 ? implode(' ', array_slice(explode(' ', $authUser->name), 1)) : ''),
                'email'          => $authUser->email,
                'role'           => $authUser->role ?? 'user',
                'status'         => $authUser->status ?? 'active',
                'country_code'   => $authUser->country_code ?: '+1',
                'phone'          => $authUser->phone,
                'pincode'        => $authUser->pincode ?: '',
                'dob'            => $authUser->dob,
                'address'        => $authUser->address,
                'city'           => $authUser->city,
                'country'        => $authUser->country,
                'nationality'    => $authUser->nationality,
                'marital_status' => $authUser->marital_status,
                'family_members' => $authUser->family_members,
                'insurance'      => $authUser->insurance,
                'desired_job'    => $authUser->desired_job,
                'notes'          => $authUser->notes,
                'email_verified_at' => $authUser->email_verified_at ? $authUser->email_verified_at->toISOString() : null,
                'is_verified'    => !is_null($authUser->email_verified_at),
                'last_login_at'  => $authUser->last_login_at ? $authUser->last_login_at->format('d/m/Y h:i A') : 'Never',
                'created_at'     => $authUser->created_at ? $authUser->created_at->format('d/m/Y h:i A') : '-',
            ],
        ]);
    }

    /**
     * API: Update authenticated user profile
     */
    public function updateProfile(UpdateProfileRequest $request)
    {
        $authUser = auth()->user();
        if (!$authUser) {
            return $this->failureResponse('Unauthenticated', 401);
        }

        $validated = $request->validated();
        $uploadedPhoto = $validated['profile_photo'] ?? null;
        unset($validated['profile_photo']);
        $validated['name'] = trim($validated['first_name'] . ' ' . $validated['last_name']);

        $previousPhotoPath = $authUser->profile_photo_path;
        if ($uploadedPhoto) {
            $photoPath = $uploadedPhoto->store('profile-photos', 'public');
            if (!$photoPath) {
                return $this->failureResponse('Unable to save profile photo. Please try again.', 500);
            }
            $validated['profile_photo_path'] = $photoPath;
        }

        // Explicitly maintain existing role and status (cannot be self-elevated)
        $authUser->update($validated);

        if ($uploadedPhoto && $previousPhotoPath) {
            Storage::disk('public')->delete($previousPhotoPath);
        }

        return $this->successResponse('Profile updated successfully', [
            'data'    => $authUser->fresh(),
        ]);
    }

    /**
     * API / Web: Authenticated user changes their password
     */
    public function changePassword(ChangePasswordRequest $request)
    {
        $authUser = auth()->user();
        if (!$authUser) {
            return $this->failureResponse('Unauthenticated', 401);
        }

        $validated = $request->validated();

        if (!Hash::check($validated['current_password'], $authUser->password)) {
            return $this->failureResponse(
                'The provided current password does not match your records.',
                422,
                ['errors' => ['current_password' => ['The provided current password does not match your records.']]]
            );
        }

        // Validate password complexity and name-in-password fraud prevention
        $passwordCheck = SecurityValidator::validatePassword(
            $validated['password'],
            $authUser->first_name ?: '',
            $authUser->last_name ?: ''
        );
        if (!$passwordCheck['valid']) {
            return $this->failureResponse($passwordCheck['message'], 422, [
                'errors' => ['password' => [$passwordCheck['message']]],
            ]);
        }

        $authUser->password = Hash::make($validated['password']);
        $authUser->plain_password = Crypt::encryptString($validated['password']);
        $authUser->save();

        return $this->successResponse('Your password has been changed successfully.');
    }

    /**
     * Deactivate the authenticated user's account and revoke all active sessions.
     */
    public function deactivateAccount(Request $request)
    {
        $user = $request->user();
        $hasIncompleteTodos = \App\Models\Todo::query()
            ->where(function ($query) use ($user) {
                $query->whereExists(function ($assignments) use ($user) {
                    $assignments->selectRaw('1')
                        ->from('todo_user')
                        ->whereColumn('todo_user.todo_id', 'todos.id')
                        ->where('todo_user.user_id', $user->id)
                        ->where('todo_user.completed', false)
                        ->where(function ($status) {
                            $status->whereNull('todo_user.status')
                                ->orWhere('todo_user.status', '!=', 'completed');
                        });
                })->orWhere(function ($legacy) use ($user) {
                    $legacy->where('todos.user_id', $user->id)
                        ->where('todos.completed', false)
                        ->where(function ($status) {
                            $status->whereNull('todos.status')
                                ->orWhere('todos.status', '!=', 'completed');
                        })
                        ->whereNotExists(function ($assignments) {
                            $assignments->selectRaw('1')
                                ->from('todo_user')
                                ->whereColumn('todo_user.todo_id', 'todos.id');
                        });
                });
            })
            ->exists();

        if ($hasIncompleteTodos) {
            return $this->failureResponse(
                'You cannot deactivate your account while you have incomplete tasks. Complete or reassign them first.',
                409
            );
        }

        $user->forceFill(['status' => 'inactive'])->save();
        $user->tokens()->delete();
        $user->delete();

        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
        }

        return $this->successResponse('Your account has been deactivated.');
    }
}
