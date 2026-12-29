import { type NavItem, type PluginNavigationItem } from '@/types';

export function withPluginItems(
  items: NavItem[],
  pluginItems: PluginNavigationItem[] | undefined,
  location: PluginNavigationItem['location'],
  params: Record<string, number> = {},
  isDisabled = false,
): NavItem[] {
  const mapped = (pluginItems ?? [])
    .filter((item) => item.location === location && item.icon_node !== undefined)
    .map((item): NavItem => {
      const href = item.url.replace(/\{(\w+)\}/g, (placeholder, key) => String(params[key] ?? placeholder));

      return {
        title: item.label,
        href,
        onlyActivePath: href,
        order: item.order,
        pluginKey: `plugin:${item.name}`,
        pluginIconNode: item.icon_node,
        isDisabled,
      };
    });

  return [...items, ...mapped].sort((a, b) => (a.order ?? 0) - (b.order ?? 0));
}
