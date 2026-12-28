import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useForm } from '@inertiajs/react';
import { type FormEventHandler, type ReactNode } from 'react';

/** Deleting something that does not come back: its name has to be written. */
export function DeleteByName({ what, name, url, children }: { what: string; name: string; url: string; children: ReactNode }) {
    const form = useForm({ confirmation: '' });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.delete(url, { preserveScroll: true });
    };

    return (
        <Dialog onOpenChange={() => form.reset()}>
            <DialogTrigger asChild>
                <Button variant="destructive">Delete {what}</Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            Delete {what} {name}?
                        </DialogTitle>
                        <DialogDescription asChild>
                            <div className="grid gap-2">{children}</div>
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="confirmation">
                            Write <span className="font-mono">{name}</span> to confirm
                        </Label>
                        <Input
                            id="confirmation"
                            value={form.data.confirmation}
                            onChange={(e) => form.setData('confirmation', e.target.value)}
                            autoComplete="off"
                            className="font-mono"
                        />
                        <InputError message={form.errors.confirmation} />
                    </div>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button
                            variant="destructive"
                            disabled={form.processing || form.data.confirmation.trim().toLowerCase() !== name.toLowerCase()}
                        >
                            Delete for good
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
