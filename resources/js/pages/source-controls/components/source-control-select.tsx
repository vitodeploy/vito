import { useQuery } from '@tanstack/react-query';
import axios from 'axios';
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import React from 'react';
import { SelectTriggerProps } from '@radix-ui/react-select';
import { SourceControl } from '@/types/source-control';
import ConnectSourceControl from '@/pages/source-controls/components/connect-source-control';
import { Button } from '@/components/ui/button';
import { TriangleAlertIcon, WifiIcon } from 'lucide-react';

export default function SourceControlSelect({
  value,
  onValueChange,
  ...props
}: {
  value: string;
  onValueChange: (value: string) => void;
} & SelectTriggerProps) {
  const query = useQuery<SourceControl[]>({
    queryKey: ['sourceControl'],
    queryFn: async () => {
      return (await axios.get('/settings/source-controls/json')).data;
    },
  });

  const status = useQuery<{ connected: boolean }>({
    queryKey: ['sourceControlStatus', value],
    queryFn: async () => {
      return (await axios.get(`/settings/source-controls/${encodeURIComponent(value)}/status`)).data;
    },
    enabled: !!value,
    staleTime: 0,
    retry: false,
  });

  return (
    <div className="flex flex-col gap-2">
      <div className="flex items-center gap-2">
        <Select value={value} onValueChange={onValueChange} disabled={query.isFetching}>
          <SelectTrigger {...props}>
            <SelectValue placeholder={query.isFetching ? 'Loading...' : 'Select a provider'} />
          </SelectTrigger>
          <SelectContent>
            <SelectGroup>
              {query.isSuccess &&
                query.data.map((sourceControl: SourceControl) => (
                  <SelectItem key={`db-${sourceControl.name}`} value={sourceControl.id.toString()}>
                    {sourceControl.name}
                  </SelectItem>
                ))}
            </SelectGroup>
          </SelectContent>
        </Select>
        <ConnectSourceControl onProviderAdded={() => query.refetch()}>
          <Button variant="outline">
            <WifiIcon />
          </Button>
        </ConnectSourceControl>
      </div>
      {value && (status.isError || (status.isSuccess && !status.data.connected)) && (
        <p className="text-destructive flex items-center gap-1.5 text-sm" role="alert">
          <TriangleAlertIcon className="size-4 shrink-0" />
          {status.isError
            ? (axios.isAxiosError(status.error) && status.error.response?.data?.message) || 'Cannot check the connection of this source control.'
            : 'Cannot connect with this source control. Its access may have expired or been revoked. Connect it again, then select it here.'}
        </p>
      )}
    </div>
  );
}
