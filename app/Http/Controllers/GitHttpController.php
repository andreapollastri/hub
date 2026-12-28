<?php

namespace App\Http\Controllers;

use App\Models\AccessToken;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Pipelines\PipelineTrigger;
use App\Services\Webhooks\WebhookDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;

/**
 * Git over HTTPS: clone, fetch and push.
 *
 * The request is authenticated with an access token, checked against the
 * project's members, and then handed to `git http-backend`, which speaks the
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
        $token = $this->authenticate($request);

        // Git shows these lines to the person, after "remote:". It is where most of them learn what a token is.
        if ($token === null) {
            return $this->plain($request->getPassword() === null || $request->getPassword() === ''
                ? 'Git signs in to Hub with an access token as the password: '.route('tokens.index')
                : "This is not a valid access token: it is unknown, revoked or expired.\n"
                    ."The password of your Hub account does not work here. Create a token and use it as the password:\n".route('tokens.index'),
                401, ['WWW-Authenticate' => 'Basic realm="Hub", charset="UTF-8"']);
        }

        $user = $token->user;

        $project = Project::where('slug', $projectSlug)->first();
        $repository = $project?->repositories()->where('slug', substr($repositorySlug, 0, -4))->first();
        $role = $project?->roleOf($user);

        if ($repository === null || $role === null) {
            return $this->plain('There is no such repository, or '.$user->email.' is not a member of its project.', 404);
        }

        if ($write && ! $role->canWrite()) {
            return $this->plain('You are a '.strtolower($role->label()).' of '.$project->name.': you can clone and fetch, not push.', 403);
        }

        if ($write && ! $token->access->canPush()) {
            return $this->plain('This access token ("'.$token->name.'") only reads. To push, use one for Git: '.route('tokens.index'), 403);
        }

        return $this->backend($request, $repository, $user, $suffix, $write && $request->isMethod('POST'));
    }

    /**
     * The token is sent as the password; the user name is ignored. A token in
     * the user name with an empty password works too, as with other hosts.
     */
    private function authenticate(Request $request): ?AccessToken
    {
        $token = AccessToken::findUsable((string) ($request->getPassword() ?: $request->getUser()));
        $token?->touchLastUsed();

        return $token;
    }

    private function backend(Request $request, Repository $repository, User $user, string $suffix, bool $pushed): Response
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
            'REMOTE_USER' => $user->email,
            'REMOTE_ADDR' => (string) $request->ip(),
        ]);

        // Where every branch and tag is before a push, to see afterwards which ones it moved.
        $before = $pushed && (PipelineTrigger::enabled() || app(WebhookDispatcher::class)->wanted($repository)) ? $repository->git()->refs() : null;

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
                $head = $repository->git()->ensureHead();
                $repository->forceFill(['pushed_at' => now(), 'default_branch' => $head ?? $repository->default_branch])->save();

                if ($before !== null) {
                    // The push is done and answered: a pipeline that cannot start must not turn it into an error.
                    // The same for a webhook.
                    $after = $repository->git()->refs();
                    rescue(fn () => app(PipelineTrigger::class)->pushed($repository, $user, $before, $after));
                    rescue(fn () => app(WebhookDispatcher::class)->pushed($repository, $user, $before, $after));
                }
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
