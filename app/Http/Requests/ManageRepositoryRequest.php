<?php

namespace App\Http\Requests;

use App\Models\Project;
use App\Models\Repository;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Something new on a repository, from an owner or a maintainer. The role is
 * checked here, before the fields: an error about a field would tell whoever
 * is not a member that the repository exists.
 */
abstract class ManageRepositoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project');
        $role = $project instanceof Project ? $project->roleOf($this->user()) : null;

        abort_if($role === null, 404);

        return $role->canManage();
    }

    protected function repository(): Repository
    {
        return $this->route('repository');
    }
}
