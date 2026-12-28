import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { plural } from '@/lib/hub';
import { type BranchRule } from '@/types/hub';
import { router, useForm } from '@inertiajs/react';
import { Lock } from 'lucide-react';
import { useState, type FormEventHandler } from 'react';

const WHO: Record<string, string> = {
    nobody: 'Nobody: only pull requests',
    owner: 'Owners',
    maintainer: 'Owners and maintainers',
    developer: 'Everybody who writes code',
};

const words = (rule: BranchRule) =>
    [
        rule.push === 'nobody' ? 'Only pull requests' : `Pushed by ${WHO[rule.push].toLowerCase()}`,
        `merged by ${WHO[rule.merge].toLowerCase()}`,
        rule.approvals > 0 && plural(rule.approvals, 'approval', 'approvals'),
        rule.pipeline && 'the pipeline has to pass',
        rule.security && 'no new problem of security',
        rule.force && 'can be rewritten',
        rule.delete && 'can be deleted',
    ]
        .filter(Boolean)
        .join(' · ');

/** The protected branches of a repository, in its settings. */
export function BranchRules({
    rules,
    url,
    own,
    branches,
    main,
}: {
    rules: BranchRule[];
    url: string;
    own: boolean;
    branches: string[];
    main: string;
}) {
    const free = [main, 'release/*'].find((name) => !rules.some((rule) => rule.pattern === name)) ?? '';

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">Protected branches</CardTitle>
                <CardDescription>
                    What has to be true before something enters a branch. The rules hold for Git, for the web editor and for pull requests, whatever
                    the role.
                </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-4">
                {rules.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        No branch is protected: whoever writes code can push to all of them, rewrite them and delete them.
                    </p>
                ) : (
                    <ul className="divide-y">
                        {rules.map((rule) => (
                            <li key={rule.id} className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0">
                                <div className="min-w-0 flex-1">
                                    <p className="flex flex-wrap items-center gap-2 font-mono text-sm font-medium">
                                        <Lock className="size-3.5" aria-hidden="true" />
                                        {rule.pattern}
                                        {!rule.pattern.includes('*') && !branches.includes(rule.pattern) && (
                                            <Badge variant="outline" className="font-sans">
                                                No such branch yet
                                            </Badge>
                                        )}
                                    </p>
                                    <p className="text-muted-foreground text-xs">{words(rule)}</p>
                                </div>
                                {own && (
                                    <div className="flex gap-2">
                                        <RuleDialog rule={rule} url={`${url}/${rule.id}`} />
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                window.confirm(`Take the protection off ${rule.pattern}?`) &&
                                                router.delete(`${url}/${rule.id}`, { preserveScroll: true })
                                            }
                                        >
                                            Remove
                                        </Button>
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {own ? (
                    <div>
                        <RuleDialog key={free} url={url} pattern={free} />
                    </div>
                ) : (
                    <p className="text-muted-foreground text-xs">Only an owner of the project changes them.</p>
                )}
            </CardContent>
        </Card>
    );
}

function RuleDialog({ rule, url, pattern = '' }: { rule?: BranchRule; url: string; pattern?: string }) {
    const [open, setOpen] = useState(false);
    const form = useForm({
        pattern: rule?.pattern ?? pattern,
        push: rule?.push ?? 'nobody',
        merge: rule?.merge ?? 'maintainer',
        approvals: rule?.approvals ?? 0,
        pipeline: rule?.pipeline ?? false,
        security: rule?.security ?? false,
        force: rule?.force ?? false,
        delete: rule?.delete ?? false,
    });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.submit(rule ? 'put' : 'post', url, { preserveScroll: true, onSuccess: () => setOpen(false) });
    };

    const who = (name: 'push' | 'merge', label: string, values: string[]) => (
        <div className="grid gap-2">
            <Label htmlFor={`rule-${name}`}>{label}</Label>
            <Select value={form.data[name]} onValueChange={(value) => form.setData(name, value)}>
                <SelectTrigger id={`rule-${name}`}>
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {values.map((value) => (
                        <SelectItem key={value} value={value}>
                            {WHO[value]}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );

    const check = (name: 'pipeline' | 'security' | 'force' | 'delete', label: string) => (
        <Label className="flex items-center gap-2 font-normal">
            <Checkbox checked={form.data[name]} onCheckedChange={(checked) => form.setData(name, checked === true)} />
            {label}
        </Label>
    );

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size={rule ? 'sm' : 'default'}>
                    {rule ? 'Change' : 'Protect a branch'}
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{rule ? `The rule of ${rule.pattern}` : 'Protect a branch'}</DialogTitle>
                        <DialogDescription>With more rules on the same branch, the strictest counts.</DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="rule-pattern">Branch</Label>
                        <Input
                            id="rule-pattern"
                            value={form.data.pattern}
                            onChange={(e) => form.setData('pattern', e.target.value)}
                            placeholder="main, release/*"
                            className="font-mono"
                            required
                        />
                        <InputError message={form.errors.pattern} />
                    </div>
                    {who('push', 'Who pushes to it', ['nobody', 'owner', 'maintainer', 'developer'])}
                    {who('merge', 'Who merges pull requests into it', ['owner', 'maintainer', 'developer'])}
                    <div className="grid gap-2">
                        <Label htmlFor="rule-approvals">Approvals a pull request needs</Label>
                        <Input
                            id="rule-approvals"
                            type="number"
                            min={0}
                            max={5}
                            value={form.data.approvals}
                            onChange={(e) => form.setData('approvals', Number(e.target.value))}
                            className="w-24"
                        />
                        <p className="text-muted-foreground text-xs">Of other people, on the last commit: after a push they are asked again.</p>
                        <InputError message={form.errors.approvals} />
                    </div>
                    {check('pipeline', 'The pipeline of the last commit has to pass')}
                    {check('security', 'A pull request brings no problem of security, high or worse')}
                    {check('force', 'Its history can be rewritten with a force-push')}
                    {check('delete', 'It can be deleted')}
                    <DialogFooter>
                        <Button disabled={form.processing}>Save</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
