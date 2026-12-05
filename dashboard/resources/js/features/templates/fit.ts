type Preview = App.Data.Blueprints.BlueprintPreviewData;
type Room = App.Data.Templates.ServerRoomData;

/** "512 MB", "1 GB", "2.5 GB": the way template resources are written. */
export function memoryWords(mb: number): string {
    return mb >= 1024 ? `${Number((mb / 1024).toFixed(1))} GB` : `${mb} MB`;
}

/**
 * Whether a template has room on the team's servers (U27). Limits are caps,
 * not reservations (D72): a replica needs about `replicaMemoryMb` to start
 * (never more than its limit), so "fits" compares the full limits and
 * "won't start" only the start need.
 */
export type TemplateFit =
    | { kind: 'unknown' }
    | { kind: 'fits'; server: string; freeMb: number }
    | {
          kind: 'tight';
          server: string;
          freeMb: number;
          needMb: number;
          limitMb: number;
      }
    | { kind: 'short'; server: string; freeMb: number; needMb: number };

/** Memory the services need to start: per replica the smaller of its limit and the start share. */
export function startNeedMb(preview: Preview, replicaMemoryMb: number): number {
    return preview.services.reduce(
        (sum, service) =>
            sum +
            Math.max(1, service.replicas) *
                Math.min(service.memoryMb, replicaMemoryMb),
        0,
    );
}

export function templateFit(
    preview: Preview,
    room: Room | null | undefined,
): TemplateFit {
    if (!room || room.freeMb === null) {
        return { kind: 'unknown' };
    }

    const { server, freeMb } = room;

    if (preview.memoryMb <= freeMb) {
        return { kind: 'fits', server, freeMb };
    }

    const needMb = startNeedMb(preview, room.replicaMemoryMb);

    return needMb <= freeMb
        ? { kind: 'tight', server, freeMb, needMb, limitMb: preview.memoryMb }
        : { kind: 'short', server, freeMb, needMb };
}

/** The sheet's line about room: a title and one sentence, null when unknown. */
export function fitWords(
    fit: TemplateFit,
): { tone: 'ok' | 'warning'; title: string; line: string | null } | null {
    switch (fit.kind) {
        case 'unknown':
            return null;
        case 'fits':
            return {
                tone: 'ok',
                title: `Fits on ${fit.server} (${memoryWords(fit.freeMb)} free)`,
                line: null,
            };
        case 'tight':
            return {
                tone: 'ok',
                title: `Starts on ${fit.server} (${memoryWords(fit.freeMb)} free)`,
                line: `It needs about ${memoryWords(fit.needMb)} to start and can use up to ${memoryWords(fit.limitMb)} when busy.`,
            };
        case 'short':
            return {
                tone: 'warning',
                title: `Not enough free memory on ${fit.server}`,
                line: `It needs about ${memoryWords(fit.needMb)} to start and ${fit.server} has ${memoryWords(fit.freeMb)} free. Stop services you don’t need or add a server.`,
            };
    }
}

/** The gallery card's note: the template can use more memory than the biggest server has. */
export function largerThanBiggest(
    preview: Preview,
    room: Room | null | undefined,
): boolean {
    return (
        room !== null &&
        room !== undefined &&
        room.largestMb !== null &&
        preview.memoryMb > room.largestMb
    );
}
