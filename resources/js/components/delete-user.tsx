import { useForm } from '@inertiajs/react';
import { FormEventHandler, useRef } from 'react';

// Components...
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

import HeadingSmall from '@/components/heading-small';

import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogTitle, DialogTrigger } from '@/components/ui/dialog';

export default function DeleteUser({ onlyOwnerOf, hasPassword }: { onlyOwnerOf: string[]; hasPassword: boolean }) {
    const passwordInput = useRef<HTMLInputElement>(null);
    const { data, setData, delete: destroy, processing, reset, errors, clearErrors } = useForm({ password: '' });

    const deleteUser: FormEventHandler = (e) => {
        e.preventDefault();

        destroy(route('profile.destroy'), {
            preserveScroll: true,
            onSuccess: () => closeModal(),
            onError: () => passwordInput.current?.focus(),
            onFinish: () => reset(),
        });
    };

    const closeModal = () => {
        clearErrors();
        reset();
    };

    return (
        <div className="space-y-6">
            <HeadingSmall title="Your data" description="Everything Hub knows about you in one file: account, projects, tokens, keys, security log" />
            <Button variant="outline" asChild>
                <a href="/settings/profile/export">Download your data</a>
            </Button>

            <HeadingSmall title="Delete account" description="Your tokens, your keys and your place in the projects go with it" />
            <div className="space-y-4 rounded-lg border border-red-100 bg-red-50 p-4 dark:border-red-200/10 dark:bg-red-700/10">
                <div className="relative space-y-0.5 text-red-600 dark:text-red-100">
                    <p className="font-medium">This cannot be undone</p>
                    <p className="text-sm">
                        {onlyOwnerOf.length === 0
                            ? 'Your commits stay in the repositories, as in every Git history.'
                            : `You are the only owner of ${onlyOwnerOf.join(', ')}. Make somebody else an owner, or delete the project, and then come back.`}
                    </p>
                </div>

                <Dialog>
                    <DialogTrigger asChild>
                        <Button variant="destructive" disabled={onlyOwnerOf.length > 0}>
                            Delete account
                        </Button>
                    </DialogTrigger>
                    <DialogContent>
                        <DialogTitle>Are you sure you want to delete your account?</DialogTitle>
                        <DialogDescription>
                            Your access tokens and SSH keys stop working at once.{' '}
                            {hasPassword ? 'Enter your password to confirm.' : 'Hub may ask you to confirm where you sign in first.'}
                        </DialogDescription>
                        <form className="space-y-6" onSubmit={deleteUser}>
                            <div className="grid gap-2">
                                {hasPassword && (
                                    <>
                                        <Label htmlFor="password" className="sr-only">
                                            Password
                                        </Label>

                                        <Input
                                            id="password"
                                            type="password"
                                            name="password"
                                            ref={passwordInput}
                                            value={data.password}
                                            onChange={(e) => setData('password', e.target.value)}
                                            placeholder="Password"
                                            autoComplete="current-password"
                                        />
                                    </>
                                )}

                                <InputError message={errors.password ?? (errors as Record<string, string>).account} />
                            </div>

                            <DialogFooter>
                                <DialogClose asChild>
                                    <Button variant="secondary" onClick={closeModal}>
                                        Cancel
                                    </Button>
                                </DialogClose>

                                <Button variant="destructive" disabled={processing} asChild>
                                    <button type="submit">Delete account</button>
                                </Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>
            </div>
        </div>
    );
}
