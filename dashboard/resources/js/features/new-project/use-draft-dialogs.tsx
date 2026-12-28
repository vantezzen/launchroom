import { useState } from 'react';
import type { ReactNode } from 'react';
import { pasteIntoDraft, setDraftValue } from '@/features/variables/draft';
import type { DraftRow, VariablesDraft } from '@/features/variables/draft';
import {
    DraftPasteDialog,
    DraftVariableDialog,
} from '@/features/variables/draft-variables';
import { useEnvPaste } from '@/features/variables/use-env-paste';
import { AppSelect } from './app-select';

type Scope = App.Data.Variables.ReferenceScopeData;

export type VariableTarget = {
    id: string;
    name: string;
    draft: VariablesDraft;
    rows: DraftRow[];
    scopes: Scope[];
};

/**
 * "Paste .env" and "Add variable" for the services of the page: opened by
 * their buttons or by pasting a `.env` anywhere outside a field. With
 * several services the dialogs ask for which one.
 */
export function useDraftDialogs(
    targets: VariableTarget[],
    onChange: (id: string, draft: VariablesDraft) => void,
): {
    paste: (target?: string) => void;
    add: (target?: string) => void;
    dialogs: ReactNode;
} {
    const [target, setTarget] = useState<string | null>(null);
    const [text, setText] = useState<string | null>(null);
    const [adding, setAdding] = useState(false);
    const current =
        targets.find((item) => item.id === target) ?? targets[0] ?? null;
    const open = (content: string, id?: string) => {
        setTarget(id ?? null);
        setAdding(false);
        setText(content);
    };

    useEnvPaste(current !== null && text === null && !adding, (content) =>
        open(content),
    );

    const select = targets.length > 1 && current && (
        <AppSelect
            id="variable-app"
            apps={targets}
            value={current.id}
            onChange={setTarget}
        />
    );

    return {
        paste: (id) => open('', id),
        add: (id) => {
            setTarget(id ?? null);
            setAdding(true);
        },
        dialogs: current && (
            <>
                <DraftPasteDialog
                    text={text}
                    onTextChange={setText}
                    draft={current.draft}
                    onPaste={(entries) =>
                        onChange(
                            current.id,
                            pasteIntoDraft(current.draft, entries),
                        )
                    }
                >
                    {select}
                </DraftPasteDialog>
                <DraftVariableDialog
                    open={adding}
                    onOpenChange={setAdding}
                    draft={current.draft}
                    scopes={current.scopes}
                    onAdd={(key, value, secret) =>
                        onChange(
                            current.id,
                            setDraftValue(current.draft, key, {
                                value,
                                secret,
                            }),
                        )
                    }
                    onPasteEnv={open}
                >
                    {select}
                </DraftVariableDialog>
            </>
        ),
    };
}
