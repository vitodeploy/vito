import { FormEvent, ReactNode, useState } from 'react';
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
import { Form, FormField, FormFields } from '@/components/ui/form';
import { useForm } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { LoaderCircle } from 'lucide-react';
import { Label } from '@/components/ui/label';
import { Input } from '@/components/ui/input';
import InputError from '@/components/ui/input-error';
import { Checkbox } from '@/components/ui/checkbox';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useDatabaseServices } from '@/hooks/use-databases';

type CreateForm = {
  service_id: string;
  username: string;
  password: string;
  remote: boolean;
  host: string;
  permission: string;
};

export default function CreateDatabaseUser({
  server,
  usesHost = true,
  serviceId,
  onDatabaseUserCreated,
  children,
}: {
  server: number;
  usesHost?: boolean;
  serviceId?: number;
  onDatabaseUserCreated?: () => void;
  children: ReactNode;
}) {
  const [open, setOpen] = useState(false);
  const databaseServices = useDatabaseServices(server, open);
  const services = databaseServices.services;

  const form = useForm<CreateForm>({
    service_id: '',
    username: '',
    password: '',
    remote: false,
    host: '',
    permission: 'admin',
  });

  const service = serviceId ? services.find((item) => item.id === serviceId) : databaseServices.preferred(services, form.data.service_id);
  const serviceUsesHost = service?.uses_host ?? usesHost;

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (!service) {
      return;
    }
    form.transform((data) => ({ ...data, service_id: service.id.toString() }));
    form.post(`/servers/${server}/database/users`, {
      onSuccess: () => {
        form.reset();
        setOpen(false);
        if (onDatabaseUserCreated) {
          onDatabaseUserCreated();
        }
      },
    });
  };

  const handleServiceChange = (value: string) => {
    form.setData({ ...form.data, service_id: value, remote: false, host: '' });
  };

  const handleOpenChange = (value: boolean) => {
    setOpen(value);
    if (value && form.data.service_id) {
      handleServiceChange('');
    }
  };

  return (
    <Dialog open={open} onOpenChange={handleOpenChange}>
      <DialogTrigger asChild>{children}</DialogTrigger>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Create database user</DialogTitle>
          <DialogDescription className="sr-only">Create new database user</DialogDescription>
        </DialogHeader>
        <Form className="p-4" id="create-database-user-form" onSubmit={submit}>
          <FormFields>
            {!service && databaseServices.loaded && <p className="text-muted-foreground text-sm">No database service is ready on this server.</p>}
            {!serviceId && services.length > 1 ? (
              <FormField>
                <Label htmlFor="service_id">Service</Label>
                <Select onValueChange={handleServiceChange} value={service?.id.toString() ?? ''}>
                  <SelectTrigger id="service_id">
                    <SelectValue placeholder="Select service" />
                  </SelectTrigger>
                  <SelectContent>
                    {services.map((item) => (
                      <SelectItem key={item.id} value={item.id.toString()} disabled={item.status !== 'ready'}>
                        {databaseServices.label(item, true)}
                        {item.status !== 'ready' && <span className="text-muted-foreground"> · {item.status}</span>}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                <InputError message={form.errors.service_id} />
              </FormField>
            ) : (
              <InputError message={form.errors.service_id} />
            )}
            <FormField>
              <Label htmlFor="username">Username</Label>
              <Input
                type="text"
                id="username"
                name="username"
                value={form.data.username}
                onChange={(e) => form.setData('username', e.target.value)}
              />
              <InputError message={form.errors.username} />
            </FormField>
            <FormField>
              <Label htmlFor="password">Password</Label>
              <Input
                type="password"
                id="password"
                name="password"
                value={form.data.password}
                onChange={(e) => form.setData('password', e.target.value)}
              />
              <InputError message={form.errors.password} />
            </FormField>
            <FormField>
              <Label htmlFor="permission">Permission</Label>
              <Select value={form.data.permission} onValueChange={(value) => form.setData('permission', value)}>
                <SelectTrigger>
                  <SelectValue placeholder="Select permission" />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="admin">Admin (Full Access)</SelectItem>
                  <SelectItem value="write">Write (No Drop/Truncate)</SelectItem>
                  <SelectItem value="read">Read Only</SelectItem>
                </SelectContent>
              </Select>
              <InputError message={form.errors.permission} />
            </FormField>
            {serviceUsesHost && (
              <>
                <FormField>
                  <div className="flex items-center space-x-3">
                    <Checkbox id="remote" name="remote" checked={form.data.remote} onClick={() => form.setData('remote', !form.data.remote)} />
                    <Label htmlFor="remote">Allow remote connection</Label>
                  </div>
                  <InputError message={form.errors.remote} />
                </FormField>
                {form.data.remote && (
                  <FormField>
                    <Label htmlFor="host">Allow connection from (% for all)</Label>
                    <Input type="text" id="host" name="host" value={form.data.host} onChange={(e) => form.setData('host', e.target.value)} />
                    <InputError message={form.errors.host} />
                  </FormField>
                )}
              </>
            )}
          </FormFields>
        </Form>
        <DialogFooter>
          <DialogClose asChild>
            <Button type="button" variant="outline">
              Cancel
            </Button>
          </DialogClose>
          <Button form="create-database-user-form" type="submit" disabled={form.processing || !service}>
            {form.processing && <LoaderCircle className="animate-spin" />}
            Create
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
