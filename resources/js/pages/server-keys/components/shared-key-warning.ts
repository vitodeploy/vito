export type SharedKeyServer = { id: number; name: string };

export function sharedKeyWarning(servers: SharedKeyServer[]): string {
  if (servers.length === 0) return '';

  const names = servers.map((server) => `${server.name} (#${server.id})`).join(', ');

  return `These servers do not have their own key yet. They lose access if they are the same machine as another server: ${names}.`;
}
