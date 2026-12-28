import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FormEvent } from 'react';
import { Form, FormField, FormFields } from '@/components/ui/form';
import { Button } from '@/components/ui/button';
import { useForm } from '@inertiajs/react';
import { LoaderCircleIcon } from 'lucide-react';
import { Label } from '@/components/ui/label';
import { Input } from '@/components/ui/input';
import InputError from '@/components/ui/input-error';
import { TagsInput } from '@/components/ui/tags-input';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';

type RepositoryFormData = {
  type: 'repository' | 'ppa';
  name: string;
  uri: string;
  suites: string[];
  components: string[];
  architectures: string[];
  key_url: string;
  ppa: string;
};

export default function RepositoryForm({
  open,
  onOpenChange,
  serverId,
  ppaSupported,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  serverId: number;
  ppaSupported: boolean;
}) {
  const form = useForm<RepositoryFormData>({
    type: 'repository',
    name: '',
    uri: '',
    suites: [],
    components: [],
    architectures: [],
    key_url: '',
    ppa: '',
  });

  const errors = form.errors as Record<string, string | undefined>;
  const errorFor = (field: string) => errors[field] ?? Object.entries(errors).find(([key]) => key.startsWith(`${field}.`))?.[1];

  const submit = (e: FormEvent) => {
    e.preventDefault();
    form.post(`/servers/${serverId}/security/repositories`, { preserveScroll: true, onSuccess: () => onOpenChange(false) });
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-lg" onCloseAutoFocus={(e) => e.preventDefault()}>
        <DialogHeader>
          <DialogTitle>Add repository</DialogTitle>
          <DialogDescription>Add an APT repository to this server. Vito runs apt-get update afterwards and shows its health.</DialogDescription>
        </DialogHeader>
        <Form id="apt-repository-form" onSubmit={submit} className="p-4">
          <FormFields>
            {ppaSupported && (
              <Tabs value={form.data.type} onValueChange={(value) => form.setData('type', value as RepositoryFormData['type'])}>
                <TabsList>
                  <TabsTrigger value="repository">Repository</TabsTrigger>
                  <TabsTrigger value="ppa">PPA</TabsTrigger>
                </TabsList>
              </Tabs>
            )}

            {form.data.type === 'ppa' ? (
              <FormField>
                <Label htmlFor="ppa">PPA</Label>
                <Input id="ppa" placeholder="ppa:owner/name" value={form.data.ppa} onChange={(e) => form.setData('ppa', e.target.value)} />
                <p className="text-muted-foreground text-xs">Added with add-apt-repository, which also installs the PPA&apos;s signing key.</p>
                <InputError message={errorFor('ppa')} />
              </FormField>
            ) : (
              <>
                <FormField>
                  <Label htmlFor="name">Name</Label>
                  <Input id="name" placeholder="acme" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                  <p className="text-muted-foreground text-xs">Saved as /etc/apt/sources.list.d/vito-{form.data.name || 'name'}.sources.</p>
                  <InputError message={errorFor('name')} />
                </FormField>

                <FormField>
                  <Label htmlFor="uri">URI</Label>
                  <Input
                    id="uri"
                    placeholder="https://apt.example.com/debian"
                    value={form.data.uri}
                    onChange={(e) => form.setData('uri', e.target.value)}
                  />
                  <InputError message={errorFor('uri')} />
                </FormField>

                <FormField>
                  <Label htmlFor="suites">Suites</Label>
                  <TagsInput
                    id="suites"
                    value={form.data.suites}
                    onValueChange={(tags) => form.setData('suites', tags)}
                    separator={/\s+/}
                    placeholder="stable (press Enter to add)"
                  />
                  <p className="text-muted-foreground text-xs">
                    For a flat repository use a single suite ending in / (for example ./) and no components.
                  </p>
                  <InputError message={errorFor('suites')} />
                </FormField>

                <FormField>
                  <Label htmlFor="components">Components</Label>
                  <TagsInput
                    id="components"
                    value={form.data.components}
                    onValueChange={(tags) => form.setData('components', tags)}
                    separator={/\s+/}
                    placeholder="main (press Enter to add)"
                  />
                  <InputError message={errorFor('components')} />
                </FormField>

                <FormField>
                  <Label htmlFor="architectures">Architectures (optional)</Label>
                  <TagsInput
                    id="architectures"
                    value={form.data.architectures}
                    onValueChange={(tags) => form.setData('architectures', tags)}
                    separator={/\s+/}
                    placeholder="amd64 (press Enter to add)"
                  />
                  <InputError message={errorFor('architectures')} />
                </FormField>

                <FormField>
                  <Label htmlFor="key_url">Signing key URL (optional)</Label>
                  <Input
                    id="key_url"
                    placeholder="https://apt.example.com/key.gpg"
                    value={form.data.key_url}
                    onChange={(e) => form.setData('key_url', e.target.value)}
                  />
                  <p className="text-muted-foreground text-xs">Downloaded over HTTPS and stored in /etc/apt/keyrings for this repository only.</p>
                  <InputError message={errorFor('key_url')} />
                </FormField>
              </>
            )}
            <InputError message={errorFor('repository')} />
          </FormFields>
        </Form>
        <DialogFooter>
          <DialogClose asChild>
            <Button variant="outline">Close</Button>
          </DialogClose>
          <Button form="apt-repository-form" type="submit" disabled={form.processing}>
            {form.processing && <LoaderCircleIcon className="animate-spin" />}
            Add
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
