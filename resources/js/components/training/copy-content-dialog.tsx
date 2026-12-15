import { router } from '@inertiajs/react';
import { Copy } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { copy } from '@/routes/training/sections';
import type { ContentPosition, CopySource } from '@/types/training';

/**
 * One-off starting point for an empty position: copies every station of
 * another position into it. The two are independent afterwards.
 */
export function CopyContentDialog({
    source,
    target,
}: {
    source: CopySource;
    target: ContentPosition;
}) {
    const [open, setOpen] = useState(false);
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string>();

    function submit() {
        setProcessing(true);
        setError(undefined);

        router.post(
            copy().url,
            { from: source.value, to: target.value },
            {
                preserveScroll: true,
                onSuccess: () => setOpen(false),
                onError: (errors) =>
                    setError(Object.values(errors)[0] as string | undefined),
                onFinish: () => setProcessing(false),
            },
        );
    }

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline">
                    <Copy className="size-4" /> Copy from {source.value}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Copy {source.label}?</DialogTitle>
                    <DialogDescription>
                        This copies all {source.stations}{' '}
                        {source.stations === 1 ? 'station' : 'stations'} — with
                        their categories, items, attachments and quizzes — into{' '}
                        {target.label}. Afterwards the two are separate: changes
                        in one never affect the other. Trainee progress and quiz
                        results are not copied.
                    </DialogDescription>
                </DialogHeader>
                <InputError message={error} />
                <DialogFooter>
                    <Button
                        variant="ghost"
                        onClick={() => setOpen(false)}
                        disabled={processing}
                    >
                        Cancel
                    </Button>
                    <Button onClick={submit} disabled={processing}>
                        {processing ? <Spinner /> : <Copy className="size-4" />}
                        Copy content
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
