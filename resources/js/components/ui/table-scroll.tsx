import { cn } from '@/lib/utils';
import type { ComponentProps } from 'react';

/**
 * Lets a wide table scroll sideways inside its card. The page itself never scrolls sideways (the layout clips it, so the
 * sticky action bars keep working), so without this the last columns of a narrow screen could not be reached.
 */
export function TableScroll({ className, ...props }: ComponentProps<'div'>) {
    return <div data-slot="table-scroll" className={cn('w-full overflow-x-auto', className)} {...props} />;
}
