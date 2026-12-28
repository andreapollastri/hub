<?php

namespace App\Enums;

/**
 * What the security log records. The value is stored: rename a case if you
 * like, never a value.
 */
enum AuditAction: string
{
    case Registered = 'account.registered';
    case SignedIn = 'account.signed_in';
    case SignInFailed = 'account.sign_in_failed';
    case SignInBlocked = 'account.sign_in_blocked';
    case SignedOut = 'account.signed_out';
    case SessionsEnded = 'account.sessions_ended';
    case PasswordChanged = 'account.password_changed';
    case PasswordReset = 'account.password_reset';
    case EmailChanged = 'account.email_changed';
    case AccountDeleted = 'account.deleted';
    case AdminGranted = 'account.admin_granted';
    case AdminRevoked = 'account.admin_revoked';
    case AccountSuspended = 'account.suspended';
    case AccountResumed = 'account.resumed';
    case PasswordLinkMade = 'account.password_link_made';
    case DoorsClosed = 'account.doors_closed';
    case DataExported = 'account.data_exported';
    case SsoLinked = 'account.sso_linked';
    case SsoUnlinked = 'account.sso_unlinked';
    case Invited = 'member.invited';
    case InvitationWithdrawn = 'member.invitation_withdrawn';
    case TwoFactorEnabled = 'two_factor.enabled';
    case TwoFactorDisabled = 'two_factor.disabled';
    case RecoveryCodesRenewed = 'two_factor.recovery_codes_renewed';
    case RecoveryCodeUsed = 'two_factor.recovery_code_used';
    case PasskeyAdded = 'passkey.added';
    case PasskeyRemoved = 'passkey.removed';
    case TokenCreated = 'token.created';
    case TokenRevoked = 'token.revoked';
    case SshKeyAdded = 'ssh_key.added';
    case SshKeyRemoved = 'ssh_key.removed';

    case ProjectCreated = 'project.created';
    case ProjectChanged = 'project.changed';
    case ProjectDeleted = 'project.deleted';
    case MemberAdded = 'member.added';
    case MemberRoleChanged = 'member.role_changed';
    case MemberRemoved = 'member.removed';
    case RepositoryCreated = 'repository.created';
    case RepositoryChanged = 'repository.changed';
    case RepositoryMoved = 'repository.moved';
    case RepositoryDeleted = 'repository.deleted';
    case RepositoryRestored = 'repository.restored';
    case BranchProtected = 'branch.protected';
    case BranchRuleChanged = 'branch.rule_changed';
    case BranchUnprotected = 'branch.unprotected';
    case PullRequestMerged = 'pull_request.merged';
    case FindingDismissed = 'security.finding_dismissed';
    case FindingReopened = 'security.finding_reopened';
    case SecretAllowed = 'security.secret_allowed';
    case SecretsRuleChanged = 'security.secrets_rule_changed';
    case DeploymentAsked = 'deployment.asked';
    case DeploymentApproved = 'deployment.approved';
    case DeploymentRejected = 'deployment.rejected';
    case RolledBack = 'deployment.rolled_back';
    case EnvironmentChanged = 'deployment.environment_changed';
    case ApplicationCreated = 'deployment.application_created';
    case SecretSet = 'secret.set';
    case SecretDeleted = 'secret.deleted';
    case WebhookAdded = 'webhook.added';
    case WebhookRemoved = 'webhook.removed';
    case DeployTokenCreated = 'deploy_token.created';
    case DeployTokenRevoked = 'deploy_token.revoked';
    case MirrorAdded = 'mirror.added';
    case MirrorChanged = 'mirror.changed';
    case MirrorOverwritten = 'mirror.overwritten';
    case MirrorRemoved = 'mirror.removed';
    case PackagePublished = 'package.published';
    case PackageRemoved = 'package.removed';
    case PackageRulesChanged = 'package.rules_changed';
    case Pushed = 'code.pushed';
    case ForcePushed = 'code.force_pushed';
    case Fetched = 'code.fetched';
    case Downloaded = 'code.downloaded';

    case ServerAdded = 'server.cipi_added';
    case ServerChanged = 'server.cipi_changed';
    case ServerRemoved = 'server.cipi_removed';
    case PeopleRulesChanged = 'server.people_changed';
    case SsoChanged = 'server.sso_changed';
    case BackupStarted = 'server.backup_started';
    case BackupsChanged = 'server.backups_changed';
    case RecoverySheetRead = 'server.recovery_sheet_read';
    case UpdateStarted = 'server.update_started';
    case UpdatesChanged = 'server.updates_changed';

    public function label(): string
    {
        return match ($this) {
            self::Registered => 'Account created',
            self::SignedIn => 'Signed in',
            self::SignInFailed => 'Sign-in failed',
            self::SignInBlocked => 'Sign-in blocked for a minute',
            self::SignedOut => 'Signed out',
            self::SessionsEnded => 'Other browsers signed out',
            self::PasswordChanged => 'Password changed',
            self::PasswordReset => 'Password reset',
            self::EmailChanged => 'Email address changed',
            self::AccountDeleted => 'Account deleted',
            self::AdminGranted => 'Made an administrator',
            self::AdminRevoked => 'No longer an administrator',
            self::AccountSuspended => 'Account suspended',
            self::AccountResumed => 'Account back in use',
            self::PasswordLinkMade => 'Link for a new password made',
            self::DoorsClosed => 'Signed out, tokens and keys deleted',
            self::DataExported => 'Personal data exported',
            self::SsoLinked => 'Tied to an account of single sign-on',
            self::SsoUnlinked => 'Untied from an account of single sign-on',
            self::Invited => 'Invited',
            self::InvitationWithdrawn => 'Invitation withdrawn',
            self::TwoFactorEnabled => 'Two-factor authentication turned on',
            self::TwoFactorDisabled => 'Two-factor authentication turned off',
            self::RecoveryCodesRenewed => 'New recovery codes',
            self::RecoveryCodeUsed => 'Recovery code used',
            self::PasskeyAdded => 'Passkey added',
            self::PasskeyRemoved => 'Passkey removed',
            self::TokenCreated => 'Access token created',
            self::TokenRevoked => 'Access token revoked',
            self::SshKeyAdded => 'SSH key added',
            self::SshKeyRemoved => 'SSH key removed',
            self::ProjectCreated => 'Project created',
            self::ProjectChanged => 'Project changed',
            self::ProjectDeleted => 'Project deleted',
            self::MemberAdded => 'Member added',
            self::MemberRoleChanged => 'Role changed',
            self::MemberRemoved => 'Member removed',
            self::RepositoryCreated => 'Repository created',
            self::RepositoryChanged => 'Repository changed',
            self::RepositoryMoved => 'Repository moved',
            self::RepositoryDeleted => 'Repository deleted',
            self::RepositoryRestored => 'Repository restored from a backup',
            self::BranchProtected => 'Branch protected',
            self::BranchRuleChanged => 'Rule of a branch changed',
            self::BranchUnprotected => 'Branch no longer protected',
            self::PullRequestMerged => 'Pull request merged',
            self::FindingDismissed => 'Security finding dismissed',
            self::FindingReopened => 'Security finding opened again',
            self::SecretAllowed => 'Secret pushed on purpose',
            self::SecretsRuleChanged => 'Rule about secrets in a push changed',
            self::DeploymentAsked => 'Deploy asked for',
            self::DeploymentApproved => 'Deploy approved',
            self::DeploymentRejected => 'Deploy rejected',
            self::RolledBack => 'Rollback asked for',
            self::EnvironmentChanged => 'Environment changed',
            self::ApplicationCreated => 'Application created on a server',
            self::SecretSet => 'Secret set',
            self::SecretDeleted => 'Secret deleted',
            self::WebhookAdded => 'Webhook added',
            self::WebhookRemoved => 'Webhook removed',
            self::DeployTokenCreated => 'Deploy token created',
            self::DeployTokenRevoked => 'Deploy token deleted',
            self::MirrorAdded => 'Copy on GitHub added',
            self::MirrorChanged => 'Copy on GitHub changed',
            self::MirrorOverwritten => 'Copy on GitHub overwritten',
            self::MirrorRemoved => 'Copy on GitHub no longer updated',
            self::PackagePublished => 'Package published',
            self::PackageRemoved => 'Package removed',
            self::PackageRulesChanged => 'Rules of the registry changed',
            self::Pushed => 'Pushed',
            self::ForcePushed => 'Force-pushed or deleted',
            self::Fetched => 'Cloned or fetched',
            self::Downloaded => 'Downloaded as a ZIP',
            self::ServerAdded => 'Cipi server added',
            self::ServerChanged => 'Cipi server changed',
            self::ServerRemoved => 'Cipi server removed',
            self::PeopleRulesChanged => 'Who can come in changed',
            self::SsoChanged => 'Single sign-on changed',
            self::BackupStarted => 'Backup started',
            self::BackupsChanged => 'Backups changed',
            self::RecoverySheetRead => 'Recovery sheet downloaded',
            self::UpdateStarted => 'Update of Hub started',
            self::UpdatesChanged => 'Updates of Hub changed',
        };
    }

    /** The ones worth a second look in a long list. */
    public function isWarning(): bool
    {
        return in_array($this, [
            self::SignInFailed, self::SignInBlocked, self::TwoFactorDisabled, self::RecoveryCodeUsed, self::PasswordReset, self::ForcePushed, self::RecoverySheetRead,
            self::ProjectDeleted, self::RepositoryDeleted, self::PasswordLinkMade, self::BranchUnprotected, self::MirrorAdded, self::MirrorOverwritten,
        ], true);
    }

    /**
     * The ones that happen in a project, for the filter of its page.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function projectOptions(): array
    {
        return array_values(array_map(
            fn (self $action) => ['value' => $action->value, 'label' => $action->label()],
            array_filter(self::cases(), fn (self $action) => in_array(strtok($action->value, '.'), ['project', 'member', 'repository', 'branch', 'pull_request', 'secret', 'webhook', 'deploy_token', 'package', 'code', 'security', 'deployment', 'mirror'], true) && $action !== self::PackageRulesChanged),
        ));
    }
}
