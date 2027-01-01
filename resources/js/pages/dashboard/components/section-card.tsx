import { type ReactNode } from 'react';
import { Card } from '@/components/ui/card';
import { cn } from '@/lib/utils';

export default function SectionCard({
  title,
  description,
  right,
  className,
  children,
}: {
  title: string;
  description: ReactNode;
  right?: ReactNode;
  className?: string;
  children?: ReactNode;
}) {
  return (
    <Card className={cn('min-w-0 overflow-hidden', className)}>
      <div className="flex min-h-[58px] shrink-0 flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b px-4 py-2">
        <div className="flex min-w-0 flex-col gap-0.5">
          <h2 className="text-sm leading-5 font-semibold">{title}</h2>
          <div className="text-muted-foreground text-xs">{description}</div>
        </div>
        {right}
      </div>
      {children}
    </Card>
  );
}
