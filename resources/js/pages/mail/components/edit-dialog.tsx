import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { useForm } from '@inertiajs/react';
import { LoaderCircleIcon } from 'lucide-react';
import FormSuccessful from '@/components/form-successful';
import { FormEvent } from 'react';
import InputError from '@/components/ui/input-error';
import { Form, FormFields } from '@/components/ui/form';
import DynamicField from '@/components/ui/dynamic-field';
import { DynamicFieldConfig, DynamicFieldValue } from '@/types/dynamic-field-config';
import { MailProvider } from '@/types/mail-provider';

const isSecret = (field: DynamicFieldConfig) => field.type === 'password' || field.type === 'password-with-toggle';

const initialValue = (field: DynamicFieldConfig, provider: MailProvider): DynamicFieldValue => {
  if (isSecret(field)) {
    return '';
  }

  return Object.hasOwn(provider.data, field.name) ? (provider.data[field.name] ?? '') : (field.default ?? '');
};

export default function MailProviderEditDialog({
  open,
  onOpenChange,
  provider,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  provider: MailProvider;
}) {
  const form = useForm<Record<string, DynamicFieldValue>>(
    Object.fromEntries(provider.form.map((field) => [field.name, initialValue(field, provider)])),
  );

  const submit = (e: FormEvent) => {
    e.preventDefault();
    form.put(`/admin/mail/${encodeURIComponent(provider.id)}`, {
      preserveScroll: true,
      onSuccess: () => onOpenChange(false),
    });
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-h-screen overflow-y-auto sm:max-w-xl" onCloseAutoFocus={(e) => e.preventDefault()}>
        <DialogHeader>
          <DialogTitle>Configure {provider.label}</DialogTitle>
          <DialogDescription className="sr-only">Configure mail provider</DialogDescription>
        </DialogHeader>
        <Form id="edit-mail-provider-form" className="p-4" onSubmit={submit}>
          <FormFields>
            {provider.form.map((field) => (
              <DynamicField
                key={field.name}
                value={form.data[field.name]}
                onChange={(value) => form.setData(field.name, value)}
                config={provider.configured && isSecret(field) ? { ...field, placeholder: 'Leave blank to keep the current value' } : field}
                error={form.errors[field.name]}
              />
            ))}
            <InputError message={form.errors.provider} />
          </FormFields>
        </Form>
        <DialogFooter>
          <DialogClose asChild>
            <Button variant="outline">Cancel</Button>
          </DialogClose>
          <Button form="edit-mail-provider-form" type="submit" disabled={form.processing}>
            {form.processing && <LoaderCircleIcon className="animate-spin" />}
            <FormSuccessful successful={form.recentlySuccessful} />
            Save
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
