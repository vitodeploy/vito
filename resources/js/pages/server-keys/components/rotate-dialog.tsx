import { FormEvent } from 'react';
import { useForm } from '@inertiajs/react';
import { LoaderCircleIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Form, FormField, FormFields } from '@/components/ui/form';
import InputError from '@/components/ui/input-error';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { type SharedKeyServer, sharedKeyWarning } from '@/pages/server-keys/components/shared-key-warning';
import { serversError } from '@/pages/server-keys/components/servers-error';
import { ServerKey } from '@/types/server-key';

function providerNotice(count: number, total: number) {
  if (total === 1) return 'This server was created through a provider';

  return `${count} of these servers ${count === 1 ? 'was' : 'were'} created through a provider`;
}

export default function RotateDialog({
  open,
  onOpenChange,
  servers,
  sharedKeyServers,
  onSuccess,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  servers: ServerKey[];
  sharedKeyServers: SharedKeyServer[];
  onSuccess?: () => void;
}) {
  const ready = servers.filter((server) => server.skip_reason === null);
  const skipped = servers.filter((server) => server.skip_reason !== null);
  const titled = ready.length > 0 ? ready : servers;
  const providerCount = ready.filter((server) => !server.is_custom).length;

  const form = useForm<{ servers: number[]; remove_previous_after: string }>({
    servers: ready.map((server) => server.id),
    remove_previous_after: '24',
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    form.transform((data) => ({
      ...data,
      remove_previous_after: data.remove_previous_after === 'keep' ? null : Number(data.remove_previous_after),
    }));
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
          <DialogTitle>{titled.length === 1 ? `Rotate the key of ${titled[0].name}` : `Rotate the keys of ${titled.length} servers`}</DialogTitle>
          <DialogDescription>
            Vito gives each server a new key pair, checks that it can log in with it, and only then starts using it.
          </DialogDescription>
        </DialogHeader>
        <Form id="server-key-rotate-form" onSubmit={submit} className="p-4">
          <FormFields>
            <FormField>
              {ready.length > 0 && (
                <ul className="max-h-60 divide-y overflow-y-auto rounded-md border text-sm">
                  {ready.map((server) => (
                    <li key={server.id} className="grid grid-cols-[2fr_1fr] gap-2 px-3 py-2">
                      <span className="truncate font-medium">{server.name}</span>
                      <span className="text-muted-foreground truncate">{server.provider_label}</span>
                    </li>
                  ))}
                </ul>
              )}
              {skipped.length > 0 && (
                <p className="text-muted-foreground text-sm">
                  Skipped: {skipped.map((server) => `${server.name} (${server.skip_reason})`).join(', ')}
                </p>
              )}
              <InputError message={serversError(form.errors)} />
            </FormField>
            <FormField>
              <Label htmlFor="remove_previous_after">Previous key</Label>
              <Select value={form.data.remove_previous_after} onValueChange={(value) => form.setData('remove_previous_after', value)}>
                <SelectTrigger id="remove_previous_after">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="0">Remove straight away</SelectItem>
                  <SelectItem value="24">Remove after 24 hours</SelectItem>
                  <SelectItem value="168">Remove after 7 days</SelectItem>
                  <SelectItem value="keep">Keep until I remove it</SelectItem>
                </SelectContent>
              </Select>
              <p className="text-muted-foreground text-sm">
                Until it is removed, the previous key still opens the server. Once it is gone, Vito backups made before the rotation cannot log in.
              </p>
              <InputError message={form.errors.remove_previous_after} />
            </FormField>
            {sharedKeyServers.length > 0 && form.data.remove_previous_after !== 'keep' && (
              <div className="border-warning/40 bg-warning/5 rounded-md border px-3 py-2.5 text-sm">{sharedKeyWarning(sharedKeyServers)}</div>
            )}
            {providerCount > 0 && (
              <div className="border-warning/40 bg-warning/5 rounded-md border px-3 py-2.5 text-sm">
                <p className="font-medium">{providerNotice(providerCount, ready.length)}</p>
                <p className="text-muted-foreground mt-0.5">
                  The key stored at the provider does not change. Rebuilding a server from the provider console puts the original key back, and Vito
                  can no longer log in.
                </p>
              </div>
            )}
          </FormFields>
        </Form>
        <DialogFooter>
          <DialogClose asChild>
            <Button variant="outline">Cancel</Button>
          </DialogClose>
          <Button form="server-key-rotate-form" type="submit" disabled={form.processing || ready.length === 0}>
            {form.processing && <LoaderCircleIcon className="animate-spin" />}
            Rotate keys
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
