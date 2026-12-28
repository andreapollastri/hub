import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { cn } from '@/lib/utils';
import { type Option } from '@/types/hub';

const NONE = 'none';

/** The role of a person in a project. With `none`, no role is a choice too. */
export function RoleSelect({
    id,
    roles,
    value,
    onChange,
    none,
    label,
    className,
}: {
    id?: string;
    roles: Option[];
    value: string | null;
    onChange: (role: string | null) => void;
    none?: string;
    label?: string;
    className?: string;
}) {
    return (
        <Select value={value ?? NONE} onValueChange={(picked) => onChange(picked === NONE ? null : picked)}>
            <SelectTrigger id={id} aria-label={label} className={cn('w-36', value === null && 'text-muted-foreground', className)}>
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                {none && <SelectItem value={NONE}>{none}</SelectItem>}
                {roles.map((role) => (
                    <SelectItem key={role.value} value={role.value}>
                        {role.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}
