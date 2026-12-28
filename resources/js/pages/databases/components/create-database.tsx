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
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Combobox } from '@/components/ui/combobox';
import axios from 'axios';
import { useQuery } from '@tanstack/react-query';
import { Checkbox } from '@/components/ui/checkbox';
import DatabaseUserSelect from '@/pages/database-users/components/database-user-select';
import { useDatabaseServices } from '@/hooks/use-databases';

type CreateForm = {
  service_id: string;
  name: string;
  charset: string;
  collation: string;
  user: boolean;
  existing_user_id: string;
};

const resolveCollation = (list: string[], defaultCollation: string | null, current: string): string => {
  if (current && list.includes(current)) {
    return current;
  }
  if (defaultCollation && list.includes(defaultCollation)) {
    return defaultCollation;
  }
  return list[0] ?? '';
};

export default function CreateDatabase({
  server,
  withUser = false,
  defaultCharset,
  defaultCollation,
  engines,
  onDatabaseCreated,
  children,
}: {
  server: number;
  withUser?: boolean;
  defaultCharset?: string;
  defaultCollation?: string;
  engines?: string[];
  onDatabaseCreated?: () => void;
  children: ReactNode;
}) {
  const [open, setOpen] = useState(false);
  const databaseServices = useDatabaseServices(server, open);
  const services = databaseServices.services.filter((item) => item.status === 'ready' && (!engines || engines.includes(item.name)));

  const form = useForm<CreateForm>({
    service_id: '',
    name: '',
    charset: '',
    collation: '',
    user: withUser,
    existing_user_id: '',
  });

  const service = services.find((item) => item.id.toString() === form.data.service_id) ?? services.find((item) => item.is_default) ?? services[0];
  const postgresql = (service ?? databaseServices.services.find((item) => item.is_default))?.name === 'postgresql';
  const initialCharset = defaultCharset || (postgresql ? 'UTF8' : 'utf8mb4');
  const initialCollation = defaultCollation || (postgresql ? 'C.utf8' : 'utf8mb4_0900_ai_ci');
  const ready = open && databaseServices.isFetched;
  const noEngineService = !!engines && !service;

  const charsetsQuery = useQuery<string[]>({
    queryKey: ['database-charsets', server, service?.id],
    queryFn: async () => (await axios.get(`/servers/${server}/database/charsets`, { params: { service: service?.id } })).data,
    enabled: ready,
  });
  const charsets = charsetsQuery.data ?? [];
  const charset = form.data.charset || (charsets.includes(initialCharset) ? initialCharset : '');

  const collationsQuery = useQuery<{ default: string | null; list: string[] }>({
    queryKey: ['database-collations', server, service?.id, charset],
    queryFn: async () =>
      (await axios.get(`/servers/${server}/database/collations/${encodeURIComponent(charset)}`, { params: { service: service?.id } })).data,
    enabled: ready && !!charset,
  });
  const collations = collationsQuery.data?.list ?? [];
  const collation = resolveCollation(
    collations,
    collationsQuery.data?.default ?? null,
    form.data.collation || (charset === initialCharset ? initialCollation : ''),
  );

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (noEngineService) {
      return;
    }
    form.transform((data) => ({ ...data, service_id: service?.id.toString() ?? '', charset, collation }));
    form.post(`/servers/${server}/database`, {
      onSuccess: () => {
        form.reset();
        setOpen(false);
        if (onDatabaseCreated) {
          onDatabaseCreated();
        }
      },
      onError: () => {},
    });
  };

  const handleServiceChange = (value: string) => {
    form.setData({ ...form.data, service_id: value, charset: '', collation: '', existing_user_id: '' });
  };

  const handleCharsetChange = (value: string) => {
    form.setData({ ...form.data, charset: value, collation: '' });
  };

  return (
    <Dialog open={open} onOpenChange={setOpen}>
      <DialogTrigger asChild>{children}</DialogTrigger>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Create database</DialogTitle>
          <DialogDescription className="sr-only">Create new database</DialogDescription>
        </DialogHeader>
        <Form className="p-4" id="create-database-form" onSubmit={submit}>
          <FormFields>
            {noEngineService && databaseServices.isFetched && (
              <p className="text-muted-foreground text-sm">
                No {engines.map((engine) => databaseServices.engineLabel(engine)).join(' or ')} database service is ready on this server.
              </p>
            )}
            {services.length > 1 ? (
              <FormField>
                <Label htmlFor="service_id">Service</Label>
                <Select onValueChange={handleServiceChange} value={service?.id.toString() ?? ''}>
                  <SelectTrigger id="service_id">
                    <SelectValue placeholder="Select service" />
                  </SelectTrigger>
                  <SelectContent>
                    {services.map((item) => (
                      <SelectItem key={item.id} value={item.id.toString()}>
                        {databaseServices.label(item, true)}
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
              <Label htmlFor="name">Name</Label>
              <Input type="text" id="name" name="name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
              <InputError message={form.errors.name} />
            </FormField>
            <FormField>
              <Label htmlFor="charset">Charset</Label>
              <Select onValueChange={handleCharsetChange} value={charset}>
                <SelectTrigger id="charset">
                  <SelectValue placeholder="Select charset" />
                </SelectTrigger>
                <SelectContent>
                  {charsets.map((charset) => (
                    <SelectItem key={charset} value={charset}>
                      {charset}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              <InputError message={form.errors.charset} />
            </FormField>
            <FormField>
              <Label htmlFor="collation">Collation</Label>
              <Combobox
                id="collation"
                items={collations.map((collation) => ({ value: collation, label: collation }))}
                value={collation}
                onValueChange={(value) => form.setData('collation', value)}
                placeholder="Select collation"
                searchText="Search collations..."
                noneFoundText="No collations found."
              />
              <InputError message={form.errors.collation} />
            </FormField>
            <FormField>
              <div className="flex items-center space-x-3">
                <Checkbox id="user" name="user" checked={form.data.user} onClick={() => form.setData('user', !form.data.user)} />
                <Label htmlFor="user">Link user to database</Label>
              </div>
              <InputError message={form.errors.user} />
            </FormField>
            {form.data.user && (
              <FormField>
                <Label htmlFor="existing_user_id">Database User</Label>
                <DatabaseUserSelect
                  serverId={server}
                  serviceId={service?.id}
                  value={form.data.existing_user_id}
                  onValueChange={(value) => form.setData('existing_user_id', value)}
                  create={true}
                />
                <InputError className="wrap-anywhere" message={form.errors.existing_user_id} />
              </FormField>
            )}
          </FormFields>
        </Form>
        <DialogFooter>
          <DialogClose asChild>
            <Button type="button" variant="outline">
              Cancel
            </Button>
          </DialogClose>
          <Button type="button" onClick={submit} disabled={form.processing || noEngineService}>
            {form.processing && <LoaderCircle className="animate-spin" />}
            Create
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
