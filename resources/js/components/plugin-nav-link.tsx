import { type NavItem } from '@/types';
import { Icon, PuzzleIcon } from 'lucide-react';
import { type ComponentProps } from 'react';

export function PluginNavLink({ item, ...props }: { item: NavItem } & ComponentProps<'a'>) {
  return (
    <a {...props} href={item.isDisabled ? undefined : item.href} aria-disabled={item.isDisabled}>
      {item.pluginIconNode ? <Icon iconNode={item.pluginIconNode} /> : <PuzzleIcon />}
      <span>{item.title}</span>
    </a>
  );
}
