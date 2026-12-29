import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { FormEvent } from 'react';
import { useForm, usePage } from '@inertiajs/react';
import { LoaderCircleIcon } from 'lucide-react';
import FormSuccessful from '@/components/form-successful';
import { DatabaseUser } from '@/types/database-user';
import { Database } from '@/types/database';
import { Form, FormField, FormFields } from '@/components/ui/form';
import { Label } from '@/components/ui/label';
import InputError from '@/components/ui/input-error';
import { MultiSelect } from '@/components/multi-select';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { useDatabaseServices } from '@/hooks/use-databases';

export default function LinkDatabaseUserDialog({
  open,
  onOpenChange,
  databaseUser,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  databaseUser: DatabaseUser;
}) {
  const page = usePage<{
    databases: Database[];
  }>();
  const databaseServices = useDatabaseServices(databaseUser.server_id, open);
  const service = databaseServices.services.find((item) => item.id === databaseUser.service_id);
  const serviceDatabases = page.props.databases.filter((database) => database.service_id === databaseUser.service_id);
  const isKnown = (name: string) => serviceDatabases.some((database) => database.name === name);
  const unknownDatabases = databaseUser.databases.filter((name) => name && !isKnown(name));
  const form = useForm<{
    databases: string[];
  }>({
    databases: databaseUser.databases.filter(isKnown),
  });

  const databases = serviceDatabases.map((database) => ({
    value: database.name,
    label: database.name,
  }));

  const submit = (e: FormEvent) => {
    e.preventDefault();
    form.put(`/servers/${databaseUser.server_id}/database/users/link/${databaseUser.id}`, {
      onSuccess: () => onOpenChange(false),
    });
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent onCloseAutoFocus={(e) => e.preventDefault()}>
        <DialogHeader>
          <DialogTitle>Link database user [{databaseUser.username}]</DialogTitle>
          <DialogDescription className="sr-only">Link database user</DialogDescription>
        </DialogHeader>
        <Form id="link-database-user" onSubmit={submit} className="p-4">
          <FormFields>
            {unknownDatabases.length > 0 && (
              <Alert>
                <AlertDescription>
                  This user also has access to {unknownDatabases.join(', ')}, which Vito does not know as a database. Saving removes that access.
                </AlertDescription>
              </Alert>
            )}
            <FormField>
              <Label htmlFor="databases">Databases</Label>
              <MultiSelect
                options={databases}
                onValueChange={(value) => form.setData('databases', value)}
                defaultValue={form.data.databases}
                placeholder="Select database"
                maxCount={5}
              />
              {service && databaseServices.services.length > 1 && (
                <p className="text-muted-foreground text-sm">Showing {databaseServices.label(service)} databases</p>
              )}
              <InputError className="mt-2 wrap-anywhere" message={form.errors.databases} />
            </FormField>
          </FormFields>
        </Form>
        <DialogFooter>
          <DialogClose asChild>
            <Button variant="outline">Cancel</Button>
          </DialogClose>
          <Button form="link-database-user" type="submit" disabled={form.processing}>
            {form.processing && <LoaderCircleIcon className="animate-spin" />}
            <FormSuccessful successful={form.recentlySuccessful} />
            Save
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
