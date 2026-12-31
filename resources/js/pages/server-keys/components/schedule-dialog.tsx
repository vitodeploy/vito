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

function sharedValue(values: string[]): string {
  return new Set(values).size === 1 ? values[0] : '';
}

export default function ScheduleDialog({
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
  const form = useForm<{ servers: number[]; days: string; remove_previous_after: string }>({
    servers: servers.map((server) => server.id),
    days: sharedValue(servers.map((server) => String(server.schedule?.days ?? 'never'))),
    remove_previous_after: sharedValue(servers.map((server) => String(server.schedule?.remove_previous_after ?? 24))),
  });

  const never = form.data.days === 'never';
  const incomplete = form.data.days === '' || (!never && form.data.remove_previous_after === '');

  const submit = (e: FormEvent) => {
    e.preventDefault();
    form.transform((data) => ({
      ...data,
      days: never ? null : Number(data.days),
      remove_previous_after: never ? null : Number(data.remove_previous_after),
    }));
    form.put('/admin/server-keys/schedule', {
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
          <DialogTitle>Set rotation schedule</DialogTitle>
          <DialogDescription>
            {servers.length === 1
              ? `Applies to ${servers[0].name} and replaces the schedule it has now.`
              : `Applies to the ${servers.length} selected servers and replaces the schedule they have now.`}
          </DialogDescription>
        </DialogHeader>
        <Form id="server-key-schedule-form" onSubmit={submit} className="p-4">
          <FormFields>
            <FormField>
              <Label htmlFor="days">Rotate the key</Label>
              <Select value={form.data.days} onValueChange={(value) => form.setData('days', value)}>
                <SelectTrigger id="days">
                  <SelectValue placeholder="Mixed" />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="never">Never</SelectItem>
                  <SelectItem value="30">Every 30 days</SelectItem>
                  <SelectItem value="60">Every 60 days</SelectItem>
                  <SelectItem value="90">Every 90 days</SelectItem>
                  <SelectItem value="180">Every 180 days</SelectItem>
                  <SelectItem value="365">Every year</SelectItem>
                </SelectContent>
              </Select>
              <p className="text-muted-foreground text-sm">
                Counted from the last rotation of each server. A server that is offline when its rotation is due is tried again every hour.
              </p>
              <InputError message={form.errors.days} />
            </FormField>
            <FormField>
              <Label htmlFor="remove_previous_after">Previous key</Label>
              <Select
                value={form.data.remove_previous_after}
                onValueChange={(value) => form.setData('remove_previous_after', value)}
                disabled={never}
              >
                <SelectTrigger id="remove_previous_after">
                  <SelectValue placeholder="Mixed" />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="0">Remove straight away</SelectItem>
                  <SelectItem value="24">Remove after 24 hours</SelectItem>
                  <SelectItem value="168">Remove after 7 days</SelectItem>
                </SelectContent>
              </Select>
              <p className="text-muted-foreground text-sm">A scheduled rotation only protects you once the previous key is gone.</p>
              <InputError message={form.errors.remove_previous_after} />
            </FormField>
            {sharedKeyServers.length > 0 && !never && (
              <div className="border-warning/40 bg-warning/5 rounded-md border px-3 py-2.5 text-sm">{sharedKeyWarning(sharedKeyServers)}</div>
            )}
            <div className="border-warning/40 bg-warning/5 rounded-md border px-3 py-2.5 text-sm">
              <p className="font-medium">Keep your Vito backups fresh</p>
              <p className="text-muted-foreground mt-0.5">
                A Vito backup that is older than the last rotation cannot log in to these servers. Download a new backup from Admin &gt; Vito Settings
                at least as often as you rotate.
              </p>
            </div>
            <InputError message={serversError(form.errors)} />
          </FormFields>
        </Form>
        <DialogFooter>
          <DialogClose asChild>
            <Button variant="outline">Cancel</Button>
          </DialogClose>
          <Button form="server-key-schedule-form" type="submit" disabled={form.processing || incomplete}>
            {form.processing && <LoaderCircleIcon className="animate-spin" />}
            Save schedule
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
