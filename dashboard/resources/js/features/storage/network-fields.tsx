import { ChevronRight } from 'lucide-react';
import { useId, useState } from 'react';
import InputError from '@/components/input-error';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

export type NetworkAddress = {
    host: string;
    path: string;
    port: string;
    version: App.Enums.Storage.NfsVersion;
};

export const NFS_PORT = '2049';

/** "nas:/volume1/apps", as people copy it from their storage, in two parts. */
export function splitAddress(
    typed: string,
): { host: string; path: string } | null {
    const match = typed.trim().match(/^(\[[^\]]+\]|[^:/\s]+):(\/\S*)$/);

    return match ? { host: match[1], path: match[2] } : null;
}

/** Address and folder of network storage, with port and version out of the way. */
export function NetworkFields({
    value,
    errors,
    disabled = false,
    onChange,
}: {
    value: NetworkAddress;
    errors: Record<string, string | undefined>;
    disabled?: boolean;
    onChange: (value: NetworkAddress) => void;
}) {
    const id = useId();
    const [more, setMore] = useState(
        value.port !== NFS_PORT || value.version !== '4.2',
    );
    const open = more || Boolean(errors.port ?? errors.version);

    return (
        <>
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid content-start gap-2">
                    <Label htmlFor={`${id}-host`}>Address</Label>
                    <Input
                        id={`${id}-host`}
                        value={value.host}
                        disabled={disabled}
                        placeholder="192.168.1.20 or nas.example.com"
                        autoComplete="off"
                        autoCapitalize="none"
                        spellCheck={false}
                        aria-invalid={Boolean(errors.host)}
                        onChange={(event) => {
                            const typed = event.target.value;

                            onChange({
                                ...value,
                                ...(splitAddress(typed) ?? { host: typed }),
                            });
                        }}
                    />
                    <InputError message={errors.host} />
                </div>
                <div className="grid content-start gap-2">
                    <Label htmlFor={`${id}-path`}>Folder</Label>
                    <Input
                        id={`${id}-path`}
                        value={value.path}
                        disabled={disabled}
                        placeholder="/volume1/apps"
                        autoComplete="off"
                        autoCapitalize="none"
                        spellCheck={false}
                        aria-invalid={Boolean(errors.path)}
                        onChange={(event) =>
                            onChange({ ...value, path: event.target.value })
                        }
                    />
                    <InputError message={errors.path} />
                </div>
            </div>
            <Collapsible open={open} onOpenChange={setMore}>
                <CollapsibleTrigger className="group flex items-center gap-1.5 rounded-sm type-small text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none">
                    <ChevronRight
                        aria-hidden="true"
                        className="size-3.5 transition-transform duration-fast group-data-[state=open]:rotate-90"
                    />
                    More options
                </CollapsibleTrigger>
                <CollapsibleContent className="grid grid-cols-2 gap-4 pt-4">
                    <div className="grid content-start gap-2">
                        <Label htmlFor={`${id}-port`}>Port</Label>
                        <Input
                            id={`${id}-port`}
                            value={value.port}
                            disabled={disabled}
                            inputMode="numeric"
                            autoComplete="off"
                            onChange={(event) =>
                                onChange({
                                    ...value,
                                    port: event.target.value.replace(/\D/g, ''),
                                })
                            }
                        />
                        <InputError message={errors.port} />
                    </div>
                    <div className="grid content-start gap-2">
                        <Label htmlFor={`${id}-version`}>Version</Label>
                        <Select
                            value={value.version}
                            disabled={disabled}
                            onValueChange={(version) =>
                                onChange({
                                    ...value,
                                    version:
                                        version as App.Enums.Storage.NfsVersion,
                                })
                            }
                        >
                            <SelectTrigger
                                id={`${id}-version`}
                                className="w-full"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="4.2">NFS 4.2</SelectItem>
                                <SelectItem value="4.1">
                                    NFS 4.1, without Buckets
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError message={errors.version} />
                    </div>
                </CollapsibleContent>
            </Collapsible>
        </>
    );
}
