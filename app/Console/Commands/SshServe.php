<?php

namespace App\Console\Commands;

use App\Models\FormerAddress;
use App\Models\SshKey;
use App\Services\Audit\AuditLog;
use App\Services\Git\BranchRules;
use App\Services\Git\PushRecorder;
use App\Services\Ssh\GitCommand;
use App\Services\Ssh\GitProcess;
use App\Services\Ssh\SshAccess;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;

/**
 * The other end of  git clone git@hub.example.com:project/repository.git
 *
 * sshd runs it, through installer/ssh, for whoever signed in with a key Hub
 * knows. It asks the same question the other doors ask, the role of the
 * person in the project, and then lets Git talk to Git.
 */
class SshServe extends Command
{
    protected $signature = 'hub:ssh-serve {key : the id of the SSH key}';

    protected $description = 'Serve one Git request over SSH';

    protected $hidden = true;

    public function handle(GitProcess $git, PushRecorder $pushes, AuditLog $audit): int
    {
        // An update or a restore is changing the database: what a push writes there now could be lost
        if ($this->laravel->isDownForMaintenance()) {
            return $this->refuse('Hub is being updated. Try again in a minute.');
        }

        $audit->overSsh((string) getenv('HUB_SSH_CLIENT'));
        $key = SshAccess::enabled() ? SshKey::with('user')->find($this->argument('key')) : null;

        if ($key === null || $key->user->isSuspended()) {
            return $this->refuse('Hub does not know this SSH key any more.');
        }

        $key->touchLastUsed();
        $asked = trim((string) getenv('SSH_ORIGINAL_COMMAND'));

        if ($asked === '') {
            return $this->refuse('Hi '.$key->user->name.'! The key "'.$key->name.'" works. There is no shell here, only Git: git clone '.SshAccess::login().':project/repository.git');
        }

        $command = GitCommand::parse($asked);

        if ($command === null) {
            return $this->refuse('Only Git works here, with an address like '.SshAccess::login().':project/repository.git');
        }

        $repository = FormerAddress::findRepository($command->project, $command->repository);
        $project = $repository?->project;
        $role = $project?->roleOf($key->user);

        if ($repository === null || $role === null) {
            return $this->refuse('There is no such repository, or '.$key->user->email.' is not a member of its project.');
        }

        if ($command->writes() && ! $role->canWrite()) {
            return $this->refuse('You are a '.strtolower($role->label()).' of '.$project->name.': you can clone and fetch, not push.');
        }

        if (! $command->writes()) {
            $audit->fetched($repository, $key->user);
        }

        $protocol = (string) getenv('GIT_PROTOCOL');
        $before = $command->writes() ? $repository->git()->refs() : [];
        $code = $git->run($command->program, $repository->storagePath(), preg_match('/^[A-Za-z0-9=:.,-]{1,64}$/', $protocol) === 1 ? $protocol : '',
            $command->writes() ? BranchRules::environment($repository, $role, $key->user) : BranchRules::config(['transfer.hideRefs' => 'refs/hub']));

        // A push that was refused for one branch may have moved another: look at the refs, not at the code.
        if ($command->writes() && $repository->git()->refs() !== $before) {
            $pushes->record($repository, $key->user, $before);
        }

        return $code;
    }

    /** Git shows it to the person as it is. Nothing may go to the standard output, where Git expects its protocol. */
    private function refuse(string $message): int
    {
        $output = $this->output->getOutput();
        ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln('Hub: '.$message, ConsoleOutputInterface::OUTPUT_RAW);

        return self::FAILURE;
    }
}
