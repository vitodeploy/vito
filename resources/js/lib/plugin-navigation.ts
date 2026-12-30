import { type NavItem, type PluginNavigationItem } from '@/types';
import { router } from '@inertiajs/react';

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

type LinkClick = Pick<MouseEvent, 'defaultPrevented' | 'button' | 'metaKey' | 'ctrlKey' | 'shiftKey' | 'altKey' | 'preventDefault'>;

export function visitPluginLink(event: LinkClick, href: string) {
  if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
    return;
  }

  const url = new URL(href, window.location.href);

  if (url.origin !== window.location.origin || url.pathname + url.search === window.location.pathname + window.location.search) {
    return;
  }

  event.preventDefault();

  const loadFullPage = () => {
    window.location.assign(href);
    return false;
  };

  router.visit(href, { onHttpException: loadFullPage, onNetworkError: loadFullPage });
}
