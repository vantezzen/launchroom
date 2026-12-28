import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

/** Which app of a repository with several something belongs to. */
export function AppSelect({
    id,
    apps,
    value,
    onChange,
}: {
    id: string;
    apps: { id: string; name: string }[];
    value: string;
    onChange: (id: string) => void;
}) {
    // Select reserves '' for "nothing"; the app at the root has it as its id.
    return (
        <div className="grid content-start gap-2">
            <Label htmlFor={id}>App</Label>
            <Select
                value={`/${value}`}
                onValueChange={(next) => onChange(next.slice(1))}
            >
                <SelectTrigger id={id} className="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {apps.map((app) => (
                        <SelectItem key={app.id} value={`/${app.id}`}>
                            {app.name}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );
}
