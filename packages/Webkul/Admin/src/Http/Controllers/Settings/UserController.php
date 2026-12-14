<?php

namespace Webkul\Admin\Http\Controllers\Settings;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Prettus\Repository\Criteria\RequestCriteria;
use Webkul\Admin\DataGrids\Settings\UserDataGrid;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Http\Controllers\Settings\Concerns\EnforcesPrivilegeCeiling;
use Webkul\Admin\Http\Requests\MassDestroyRequest;
use Webkul\Admin\Http\Requests\MassUpdateRequest;
use Webkul\Admin\Http\Resources\UserResource;
use Webkul\Admin\Notifications\User\Create as UserCreatedNotification;
use Webkul\Lead\Models\Pipeline;
use Webkul\User\Repositories\GroupRepository;
use Webkul\User\Repositories\RoleRepository;
use Webkul\User\Repositories\UserRepository;
use Webkul\WhatsApp\Models\Session;
use Webkul\WhatsApp\Support\WahaSessions;

class UserController extends Controller
{
    use EnforcesPrivilegeCeiling;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        protected UserRepository $userRepository,
        protected GroupRepository $groupRepository,
        protected RoleRepository $roleRepository
    ) {}

    /**
     * Display a listing of the resource.
     */
    public function index(): View|JsonResponse
    {
        if (request()->ajax()) {
            return datagrid(UserDataGrid::class)->process();
        }

        $roles = $this->roleRepository->all();

        $groups = $this->groupRepository->all();

        $pipelines = Pipeline::withoutGlobalScopes()->orderBy('name')->get(['id', 'name']);

        $whatsappSessions = WahaSessions::scope(Session::query())->orderBy('name')->get(['id', 'name']);

        return view('admin::settings.users.index', compact('roles', 'groups', 'pipelines', 'whatsappSessions'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(): View|JsonResponse
    {
        $this->validate(request(), [
            'email' => 'required|email|unique:users,email',
            'name' => 'required',
            'password' => 'nullable',
            'confirm_password' => 'nullable|required_with:password|same:password',
            'role_id' => 'required|integer|exists:roles,id',
            'status' => 'boolean|in:0,1',
            'view_permission' => 'string|in:global,group,individual',
            ...$this->pipelineRules(),
        ]);

        if (! $this->authorCanGrantRole($this->roleRepository->find(request('role_id')))) {
            return new JsonResponse([
                'message' => trans('admin::app.settings.users.index.privilege-ceiling-error'),
            ], 403);
        }

        $data = $this->withPipelineAccess(request()->all());

        if (
            isset($data['password'])
            && $data['password']
        ) {
            $data['password'] = bcrypt($data['password']);
        }

        Event::dispatch('settings.user.create.before');

        $admin = $this->userRepository->create($data);

        $admin->groups()->sync($data['groups'] ?? []);
        $admin->pipelines()->sync($data['pipelines']);
        $admin->whatsappSessions()->sync($data['whatsapp_sessions']);

        try {
            Mail::queue(new UserCreatedNotification($admin));
        } catch (\Exception $e) {
            report($e);
        }

        Event::dispatch('settings.user.create.after', $admin);

        return new JsonResponse([
            'data' => $admin,
            'message' => trans('admin::app.settings.users.index.create-success'),
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(int $id): View|JsonResponse
    {
        $admin = $this->userRepository->with(['role', 'groups'])->findOrFail($id);

        $admin->load(['pipelines:id,name', 'whatsappSessions:id,name']);

        return new JsonResponse([
            'data' => $admin,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(int $id): JsonResponse
    {
        $this->validate(request(), [
            'email' => 'required|email|unique:users,email,'.$id,
            'name' => 'required|string',
            'password' => 'nullable|string|min:6',
            'confirm_password' => 'nullable|required_with:password|same:password',
            'role_id' => 'required|integer|exists:roles,id',
            'status' => 'nullable|boolean|in:0,1',
            'view_permission' => 'required|string|in:global,group,individual',
            ...$this->pipelineRules(),
        ]);

        $authUser = auth()->guard('user')->user();

        $target = $this->userRepository->with('role')->findOrFail($id);

        // Nobody changes his own access level through this screen.
        if ($authUser->id == $target->id && (int) request('role_id') !== (int) $target->role_id) {
            return new JsonResponse([
                'message' => trans('admin::app.settings.users.index.self-role-change-error'),
            ], 403);
        }

        // Privilege ceiling: a non full administrator can neither grant a role above his own
        // nor manage (password, e-mail, role) a user who already holds such a role.
        if (
            $authUser->id != $target->id
            && (
                ! $this->authorCanGrantRole($target->role)
                || ! $this->authorCanGrantRole($this->roleRepository->find(request('role_id')))
            )
        ) {
            return new JsonResponse([
                'message' => trans('admin::app.settings.users.index.privilege-ceiling-error'),
            ], 403);
        }

        $data = $this->withPipelineAccess(request()->all());

        if (empty($data['password'])) {
            $data = Arr::except($data, ['password', 'confirm_password']);
        } else {
            $data['password'] = bcrypt($data['password']);
        }

        if ($authUser->id == $id) {
            // Belt and braces: the own role is never written from this screen.
            unset($data['role_id']);

            $data['status'] = true;

            // A non full administrator does not widen his own data scope either.
            if (! $this->authorIsFullAdmin()) {
                $data['view_permission'] = $target->view_permission;
                $data['pipelines_restricted'] = $target->pipelines_restricted;
                $data['inbox_queue'] = $target->inbox_queue;
                $data['whatsapp_restricted'] = $target->whatsapp_restricted;
                $data['groups'] = $target->groups()->allRelatedIds()->all();
                $data['pipelines'] = $target->pipelines()->allRelatedIds()->all();
                $data['whatsapp_sessions'] = $target->whatsappSessions()->allRelatedIds()->all();
            }
        }

        Event::dispatch('settings.user.update.before', $id);

        $admin = $this->userRepository->update($data, $id);

        $admin->groups()->sync($data['groups'] ?? []);
        $admin->pipelines()->sync($data['pipelines']);
        $admin->whatsappSessions()->sync($data['whatsapp_sessions']);

        Event::dispatch('settings.user.update.after', $admin);

        return new JsonResponse([
            'data' => $admin,
            'message' => trans('admin::app.settings.users.index.update-success'),
        ]);
    }

    /**
     * Access by pipeline: restricted users must keep at least one pipeline, or they could open nothing.
     *
     * @return array<string, mixed>
     */
    protected function pipelineRules(): array
    {
        return [
            'pipelines_restricted' => 'nullable|boolean',
            'inbox_queue' => 'nullable|boolean',
            'pipelines' => ['nullable', 'array', 'required_if:pipelines_restricted,1,true', 'max:200'],
            'pipelines.*' => ['integer', Rule::exists('lead_pipelines', 'id')],
            'whatsapp_restricted' => 'nullable|boolean',
            'whatsapp_sessions' => ['nullable', 'array', 'max:200'],
            'whatsapp_sessions.*' => ['integer', Rule::exists('whatsapp_sessions', 'id')],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function withPipelineAccess(array $data): array
    {
        $restricted = filter_var($data['pipelines_restricted'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $data['pipelines_restricted'] = $restricted;
        $data['inbox_queue'] = $restricted ? filter_var($data['inbox_queue'] ?? false, FILTER_VALIDATE_BOOLEAN) : true;
        $data['pipelines'] = $restricted ? array_values(array_unique(array_map('intval', $data['pipelines'] ?? []))) : [];

        $numbers = filter_var($data['whatsapp_restricted'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $data['whatsapp_restricted'] = $numbers;
        $data['whatsapp_sessions'] = $numbers ? array_values(array_unique(array_map('intval', $data['whatsapp_sessions'] ?? []))) : [];

        return $data;
    }

    /**
     * Search user results.
     */
    public function search(): JsonResource
    {
        // Who manages users keeps the full search (any searchable field, inactive users included).
        if (bouncer()->hasPermission('settings.user.users')) {
            $users = $this->userRepository
                ->pushCriteria(app(RequestCriteria::class))
                ->all();

            return UserResource::collection($users);
        }

        /**
         * Everyone else reaches this route only to pick users (activity participants, calendar filter):
         * active users they may see, matched by name/e-mail only. Filtering by role_id, view_permission
         * or status would turn the endpoint into an oracle of who holds which privileges.
         */
        $term = $this->searchTerm((string) request()->query('search', ''));

        $userIds = bouncer()->getAuthorizedUserIds();

        $users = $this->userRepository
            ->resetModel()
            ->where('status', 1)
            ->when($userIds !== null, fn ($query) => $query->whereIn('users.id', $userIds))
            ->when($term !== '', fn ($query) => $query->where(function ($query) use ($term) {
                $query->where('users.name', 'like', '%'.$term.'%')
                    ->orWhere('users.email', 'like', '%'.$term.'%');
            }))
            ->orderBy('users.name')
            ->get();

        return UserResource::collection($users);
    }

    /**
     * The text to look for in a RequestCriteria-style "search" param ("name:foo", "foo" or
     * "name:foo;email:foo"), keeping only the name/e-mail parts.
     */
    protected function searchTerm(string $search): string
    {
        foreach (explode(';', $search) as $part) {
            if (! str_contains($part, ':')) {
                return trim($part);
            }

            [$field, $value] = explode(':', $part, 2);

            if (in_array(trim($field), ['name', 'email'], true)) {
                return trim($value);
            }
        }

        return '';
    }

    /**
     * Destroy specified user.
     */
    public function destroy(int $id): JsonResponse
    {
        if ($this->userRepository->count() == 1) {
            return new JsonResponse([
                'message' => trans('admin::app.settings.users.index.last-delete-error'),
            ], 400);
        }

        try {
            Event::dispatch('user.admin.delete.before', $id);

            $this->userRepository->delete($id);

            Event::dispatch('user.admin.delete.after', $id);

            return new JsonResponse([
                'message' => trans('admin::app.settings.users.index.delete-success'),
            ], 200);
        } catch (\Exception $e) {
        }

        return new JsonResponse([
            'message' => trans('admin::app.settings.users.index.delete-failed'),
        ], 500);
    }

    /**
     * Mass Update the specified resources.
     */
    public function massUpdate(MassUpdateRequest $massDestroyRequest): JsonResponse
    {
        $count = 0;

        $users = $this->userRepository->findWhereIn('id', $massDestroyRequest->input('indices'));

        foreach ($users as $users) {
            if (auth()->guard('user')->user()->id == $users->id) {
                continue;
            }

            Event::dispatch('settings.user.update.before', $users->id);

            $this->userRepository->update([
                'status' => $massDestroyRequest->input('value'),
            ], $users->id);

            Event::dispatch('settings.user.update.after', $users->id);

            $count++;
        }

        if (! $count) {
            return response()->json([
                'message' => trans('admin::app.settings.users.index.mass-update-failed'),
            ], 400);
        }

        return response()->json([
            'message' => trans('admin::app.settings.users.index.mass-update-success'),
        ]);
    }

    /**
     * Mass Delete the specified resources.
     */
    public function massDestroy(MassDestroyRequest $massDestroyRequest): JsonResponse
    {
        $count = 0;

        $users = $this->userRepository->findWhereIn('id', $massDestroyRequest->input('indices'));

        foreach ($users as $user) {
            if (auth()->guard('user')->user()->id == $user->id) {
                continue;
            }

            Event::dispatch('settings.user.delete.before', $user->id);

            $this->userRepository->delete($user->id);

            Event::dispatch('settings.user.delete.after', $user->id);

            $count++;
        }

        if (! $count) {
            return response()->json([
                'message' => trans('admin::app.settings.users.index.mass-delete-failed'),
            ], 400);
        }

        return response()->json([
            'message' => trans('admin::app.settings.users.index.mass-delete-success'),
        ]);
    }
}
