export function serversError(errors: Partial<Record<string, string>>): string | undefined {
  return Object.entries(errors).find(([key]) => key === 'servers' || key.startsWith('servers.'))?.[1];
}
