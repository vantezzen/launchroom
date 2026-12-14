// Serializes cache values for the shared store. Next's entries hold Buffers
// (RSC payloads, route bodies) and Maps (segment data), which JSON loses, so
// they are tagged on the way out and restored on the way in.

const BUF = '\u0000lr:b';
const MAP = '\u0000lr:m';

export function encode(value: unknown): string {
  return JSON.stringify(value, function (this: Record<string, unknown>, key: string, v: unknown) {
    // JSON.stringify calls Buffer#toJSON before the replacer sees the value,
    // so read the original from the holder.
    const raw = this[key];
    if (raw instanceof Uint8Array) return { [BUF]: Buffer.from(raw.buffer, raw.byteOffset, raw.byteLength).toString('base64') };
    if (raw instanceof Map) return { [MAP]: [...raw.entries()] };
    return v;
  });
}

export function decode<T = unknown>(text: string): T {
  return JSON.parse(text, (_key, v: unknown) => {
    if (v && typeof v === 'object' && !Array.isArray(v)) {
      const o = v as Record<string, unknown>;
      if (typeof o[BUF] === 'string') return Buffer.from(o[BUF], 'base64');
      if (Array.isArray(o[MAP])) return new Map(o[MAP] as Array<[unknown, unknown]>);
    }
    return v;
  }) as T;
}

/** Joins a JSON header and a binary body into one stored value: 4-byte header length, header, body. */
export function frame(header: unknown, body: Uint8Array): Buffer {
  const head = Buffer.from(JSON.stringify(header));
  const len = Buffer.alloc(4);
  len.writeUInt32BE(head.length);
  return Buffer.concat([len, head, body]);
}

export function unframe<T>(buf: Buffer): { header: T; body: Buffer } | null {
  if (buf.length < 4) return null;
  const n = buf.readUInt32BE(0);
  if (buf.length < 4 + n) return null;
  return { header: JSON.parse(buf.toString('utf8', 4, 4 + n)) as T, body: buf.subarray(4 + n) };
}
