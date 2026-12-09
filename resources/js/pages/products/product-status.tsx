import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';
import type { CatalogProduct } from './types';

export default function ProductStatus({
    status,
}: Pick<CatalogProduct, 'status'>) {
    return (
        <Badge
            variant="outline"
            className={cn(
                'gap-1.5 whitespace-normal',
                status === 'Unpublished changes' &&
                    'border-primary/40 text-primary',
                status === 'Published' &&
                    'text-emerald-800 dark:text-emerald-300',
                status === 'Unpublished' && 'text-muted-foreground',
            )}
        >
            <span
                aria-hidden="true"
                className="size-1 shrink-0 rounded-full bg-current"
            />
            {status}
        </Badge>
    );
}
