import { type NavItem } from '@/types';
import { visitPluginLink } from '@/lib/plugin-navigation';
import { Icon, PuzzleIcon } from 'lucide-react';
import { type ComponentProps, type MouseEvent } from 'react';

export function PluginNavLink({ item, onClick, ...props }: { item: NavItem } & ComponentProps<'a'>) {
  const handleClick = (event: MouseEvent<HTMLAnchorElement>) => {
    onClick?.(event);

    if (!item.isDisabled) {
      visitPluginLink(event, item.href);
    }
  };

  return (
    <a {...props} href={item.isDisabled ? undefined : item.href} aria-disabled={item.isDisabled} onClick={handleClick}>
      {item.pluginIconNode ? <Icon iconNode={item.pluginIconNode} /> : <PuzzleIcon />}
      <span>{item.title}</span>
    </a>
  );
}
