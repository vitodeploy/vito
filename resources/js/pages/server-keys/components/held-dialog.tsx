import { FormEvent } from 'react';
import { Link, useForm } from '@inertiajs/react';
import { LoaderCircleIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Form } from '@/components/ui/form';
import InputError from '@/components/ui/input-error';
import { serversError } from '@/pages/server-keys/components/servers-error';
import { ServerKey } from '@/types/server-key';

export default function HeldDialog({
  open,
  onOpenChange,
  server,
  onSuccess,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  server: ServerKey;
  onSuccess?: () => void;
}) {
  const form = useForm<{ servers: number[]; force: boolean }>({ servers: [server.id], force: true });
  const heldBy = server.held_by;

  const submit = (e: FormEvent) => {
    e.preventDefault();
    form.post('/admin/server-keys/rotate', {
      preserveScroll: true,
      onSuccess: () => {
        onOpenChange(false);
        onSuccess?.();
      },
    });
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent onCloseAutoFocus={(e) => e.preventDefault()}>
        <DialogHeader>
          <DialogTitle>{server.name} is held</DialogTitle>
          <DialogDescription>Vito did not rotate this key because it is not sure that this is the right machine.</DialogDescription>
        </DialogHeader>
        <Form id="server-key-held-form" onSubmit={submit} className="gap-4 p-4 text-sm">
          <div className="border-destructive/40 bg-destructive/5 rounded-md border px-3 py-2.5">
            <p className="text-destructive font-medium">{server.held_reason?.replace(/\.$/, '')}</p>
            {heldBy && server.held_reason?.includes('same address') && (
              <p className="mt-0.5">
                {heldBy.name} in the project {heldBy.project} also points to {server.address}.
              </p>
            )}
          </div>
          {heldBy && <p>If both are the same machine, delete the server you do not know. Rotating both would lock one of them out.</p>}
          <p>If you checked the machine and it is yours, rotate its key anyway.</p>
          {(server.can_view || heldBy?.can_view) && (
            <div className="flex flex-wrap gap-5">
              {server.can_view && (
                <Link href={`/servers/${server.id}`} className="text-primary hover:underline">
                  Open {server.name}
                </Link>
              )}
              {heldBy?.can_view && (
                <Link href={`/servers/${heldBy.id}`} className="text-primary hover:underline">
                  Open {heldBy.name} (#{heldBy.id})
                </Link>
              )}
            </div>
          )}
          <InputError message={serversError(form.errors)} />
        </Form>
        <DialogFooter>
          <DialogClose asChild>
            <Button variant="outline">Cancel</Button>
          </DialogClose>
          <Button form="server-key-held-form" type="submit" variant="destructive" disabled={form.processing}>
            {form.processing && <LoaderCircleIcon className="animate-spin" />}
            Rotate anyway
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
