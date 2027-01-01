import { type ComponentProps } from 'react';
import { Badge } from '@/components/ui/badge';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';
import { type Tone } from '@/types/dashboard';

const dotClasses: Record<Tone | 'muted', string> = {
  danger: 'bg-danger',
  warning: 'bg-warning',
  info: 'bg-info',
  success: 'bg-success',
  muted: 'bg-muted-foreground',
};

const badgeClasses: Record<Tone, string> = {
  danger: 'text-[color:color-mix(in_oklab,var(--danger)_80%,var(--foreground))] dark:text-foreground/90',
  warning: 'text-[color:color-mix(in_oklab,var(--warning)_55%,var(--foreground))] dark:text-foreground/90',
  info: 'text-[color:color-mix(in_oklab,var(--info)_80%,var(--foreground))] dark:text-foreground/90',
  success: 'text-[color:color-mix(in_oklab,var(--success)_55%,var(--foreground))] dark:text-foreground/90',
};

export const noteClasses: Record<Tone, string> = {
  danger: 'text-[color:color-mix(in_oklab,var(--danger)_80%,var(--foreground))] dark:text-muted-foreground',
  warning: 'text-[color:color-mix(in_oklab,var(--warning)_55%,var(--foreground))] dark:text-muted-foreground',
  info: 'text-[color:color-mix(in_oklab,var(--info)_80%,var(--foreground))] dark:text-muted-foreground',
  success: 'text-[color:color-mix(in_oklab,var(--success)_55%,var(--foreground))] dark:text-muted-foreground',
};

export const iconClasses: Record<'danger' | 'warning', string> = {
  danger: 'bg-danger/10 text-danger dark:bg-danger/20',
  warning: 'bg-warning/10 text-warning dark:bg-warning/20',
};

export function ToneDot({ tone, className }: { tone: Tone | 'muted'; className?: string }) {
  return <span aria-hidden="true" className={cn('shrink-0 rounded-full', dotClasses[tone], className)} />;
}

export function SmallSkeleton({ className, ...props }: ComponentProps<'div'>) {
  return <Skeleton className={cn('bg-foreground/20 dark:bg-accent', className)} {...props} />;
}

export function ToneBadge({ tone, className, ...props }: { tone: Tone } & ComponentProps<'span'>) {
  return <Badge variant={tone} className={cn('text-[11px] leading-4', badgeClasses[tone], className)} {...props} />;
}

export function plural(count: number, word: string): string {
  return `${count} ${word}${count === 1 ? '' : 's'}`;
}
