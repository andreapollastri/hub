<?php

namespace App\Http\Controllers;

use App\Enums\ProjectRole;
use App\Models\AccessToken;
use App\Models\DeployToken;
use App\Models\FormerAddress;
use App\Models\PipelineRun;
use App\Models\Repository;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Git\BranchRules;
use App\Services\Git\PushRecorder;
use App\Support\TokenAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;

/**
 * Git over HTTPS: clone, fetch and push.
 *
 * The request is authenticated with an access token, checked against the
 * project's members, with a deploy token, which reads the one repository it
 * was made for, or with the token of a pipeline while it runs. Then it is handed to `git http-backend`, which speaks the
 * smart HTTP protocol. Responses are streamed, so packs never sit in memory.
 */
class GitHttpController extends Controller
{
    public function refs(Request $request, string $project, string $repository): Response
    {
        return $this->serve($request, $project, $repository, '/info/refs', $request->query('service') === 'git-receive-pack');
    }

    public function uploadPack(Request $request, string $project, string $repository): Response
    {
        return $this->serve($request, $project, $repository, '/git-upload-pack', false);
    }

    public function receivePack(Request $request, string $project, string $repository): Response
    {
        return $this->serve($request, $project, $repository, '/git-receive-pack', true);
    }

    private function serve(Request $request, string $projectSlug, string $repositorySlug, string $suffix, bool $write): Response
    {
        $credential = $this->authenticate($request);

        // Git shows these lines to the person, after "remote:". It is where most of them learn what a token is.
        if ($credential === null) {
            return $this->plain($request->getPassword() === null || $request->getPassword() === ''
                ? 'Git signs in to Hub with an access token as the password: '.route('tokens.index')
                : "This is not a valid access token: it is unknown, revoked or expired.\n"
                    ."The password of your Hub account does not work here. Create a token and use it as the password:\n".route('tokens.index'),
                401, ['WWW-Authenticate' => 'Basic realm="Hub", charset="UTF-8"']);
        }

        $repository = FormerAddress::findRepository($projectSlug, substr($repositorySlug, 0, -4));
        $project = $repository?->project;

        if (! $credential instanceof AccessToken) {
            $what = $credential instanceof DeployToken ? 'deploy token' : 'token of a pipeline';

            if ($repository === null || ! $credential->opens($repository)) {
                return $this->plain('There is no such repository, or this '.$what.' is not for it.', 404);
            }

            if ($write) {
                return $this->plain('A '.$what.' reads this repository: it does not push to it.', 403);
            }

            if ($request->isMethod('POST')) {
                app(AuditLog::class)->fetched($repository, $credential);
            }

            return $this->backend($request, $repository, null, null, $suffix, false);
        }

        if (! $credential->access->opensGit()) {
            return $this->plain('This access token ("'.$credential->name.'") installs packages: it does not open Git. Create one for Git: '.route('tokens.index'), 403);
        }

        $user = $credential->user;
        $role = $project?->roleOf($user);

        if ($repository === null || $role === null) {
            return $this->plain('There is no such repository, or '.($credential->project_id === null
                ? $user->email.' is not a member of its project.'
                : 'this access token ("'.$credential->name.'") is for another project.'), 404);
        }

        if ($write && ! $role->canWrite()) {
            return $this->plain('You are a '.strtolower($role->label()).' of '.$project->name.': you can clone and fetch, not push.', 403);
        }

        if ($write && ! $credential->access->canPush()) {
            return $this->plain('This access token ("'.$credential->name.'") only reads. To push, use one for Git: '.route('tokens.index'), 403);
        }

        if (! $write && $request->isMethod('POST')) {
            app(AuditLog::class)->fetched($repository, $user);
        }

        return $this->backend($request, $repository, $user, $write ? $role : null, $suffix, $write && $request->isMethod('POST'));
    }

    /**
     * The token is sent as the password; the user name is ignored. A token in
     * the user name with an empty password works too, as with other hosts.
     */
    private function authenticate(Request $request): AccessToken|DeployToken|PipelineRun|null
    {
        $plain = TokenAuth::plain($request);
        $token = AccessToken::findUsable($plain) ?? DeployToken::findUsable($plain);
        $token?->touchLastUsed();

        return $token ?? PipelineRun::findByToken($plain);
    }

    private function backend(Request $request, Repository $repository, ?User $user, ?ProjectRole $writes, string $suffix, bool $pushed): Response
    {
        $path = $repository->storagePath();
        $protocol = (string) $request->headers->get('Git-Protocol', '');
        $encoding = (string) $request->headers->get('Content-Encoding', '');

        $process = new Process([(string) config('hub.git_binary', 'git'), 'http-backend'], null, [
            'GIT_PROJECT_ROOT' => dirname($path),
            'GIT_HTTP_EXPORT_ALL' => '1',
            'PATH_INFO' => '/'.basename($path).$suffix,
            'REQUEST_METHOD' => $request->getMethod(),
            'QUERY_STRING' => (string) $request->server->get('QUERY_STRING', ''),
            'CONTENT_TYPE' => (string) $request->headers->get('Content-Type', ''),
            'CONTENT_LENGTH' => false,
            'HTTP_CONTENT_ENCODING' => $encoding !== '' ? $encoding : false,
            'GIT_PROTOCOL' => preg_match('/^[A-Za-z0-9=:.,-]{1,64}$/', $protocol) === 1 ? $protocol : false,
            'REMOTE_USER' => $user->email ?? 'server',
            'REMOTE_ADDR' => (string) $request->ip(),
        ] + ($writes === null ? BranchRules::config(['transfer.hideRefs' => 'refs/hub']) : BranchRules::environment($repository, $writes, $user)));

        // Where every branch and tag is before a push, to see afterwards which ones it moved.
        $before = $pushed ? $repository->git()->refs() : [];

        $process->setInput($request->getContent(true));
        $process->setTimeout(3600);
        $process->start();

        // The backend answers like a CGI script: headers, a blank line, then the body.
        $output = $process->getIterator(Process::ITER_SKIP_ERR);
        $buffer = '';
        $split = null;

        while ($split === null && $output->valid()) {
            $buffer .= $output->current();
            $output->next();

            foreach (["\r\n\r\n", "\n\n"] as $blank) {
                if (($at = strpos($buffer, $blank)) !== false) {
                    $split = [$at, strlen($blank)];
                    break;
                }
            }
        }

        if ($split === null) {
            $process->stop(0);
            Log::error('git http-backend produced no response', ['repository' => $repository->id, 'stderr' => $process->getErrorOutput()]);

            return $this->plain('The Git backend failed.', 500);
        }

        $status = 200;
        $headers = [];

        foreach (preg_split('/\r?\n/', substr($buffer, 0, $split[0])) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');

            if (strcasecmp($name, 'Status') === 0) {
                $status = (int) trim($value);
            } elseif ($name !== '') {
                $headers[$name] = trim($value);
            }
        }

        $body = substr($buffer, $split[0] + $split[1]);

        return response()->stream(function () use ($output, $body, $repository, $pushed, $before, $user) {
            echo $body;

            while ($output->valid()) {
                echo $output->current();

                if (ob_get_level() > 0) {
                    ob_flush();
                }

                flush();
                $output->next();
            }

            if ($pushed) {
                app(PushRecorder::class)->record($repository, $user, $before);
            }
        }, $status, $headers);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function plain(string $message, int $status, array $headers = []): Response
    {
        return response($message."\n", $status, $headers + ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
