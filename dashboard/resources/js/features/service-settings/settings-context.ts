export type SettingsContext = {
    route: [project: string, environment: string, service: string];
    node: App.Data.Canvas.CanvasNodeData;
    settings: App.Data.Canvas.ServiceSettingsData;
    canUpdate: boolean;
    canDelete: boolean;
    /** May run one-off commands (the Console's permission): a cron's Run now (D131). */
    canRun?: boolean;
    /** May query the data (the Data tab's permission): Maintenance (D169). */
    canQueryData?: boolean;
    /** Newer releases of an image service (D106); null for other kinds. */
    update?: App.Data.AppUpdates.ServiceUpdateData | null;
    /** Where the source lives (the repository's page on its host); null while loading. */
    origin?: App.Data.Canvas.ServiceOriginData | null;
};
