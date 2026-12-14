// A small RESP2 client over node:net (or node:tls for rediss://), enough for
// the shared cache: AUTH, SELECT, GET, SET with PX, HMGET, HSET. Commands
// written while a reply is outstanding are pipelined on the one socket and
// answered in order. Any socket error or timeout rejects every outstanding
// command and drops the connection; the next command opens a new one. The
// caller turns every failure into a cache miss.
import net from 'node:net';
import tls from 'node:tls';

export type Reply = string | number | Buffer | null | Reply[];

export class RespError extends Error {
  override name = 'RespError';
}

export interface RespOptions {
  /** redis://[user:password@]host[:port][/db] or rediss://… */
  url: string;
  connectTimeoutMs?: number;
  commandTimeoutMs?: number;
}

interface Pending {
  resolve: (r: Reply) => void;
  reject: (e: Error) => void;
  timer: NodeJS.Timeout | undefined;
  /** Replies of the connection setup (AUTH, SELECT) are checked, never returned. */
  setup: boolean;
}

export interface Endpoint {
  host: string;
  port: number;
  tls: boolean;
  username: string;
  password: string;
  db: number;
}

/** Parses a redis:// or rediss:// URL; throws on anything else. */
export function parseRedisUrl(raw: string): Endpoint {
  const u = new URL(raw);
  if (u.protocol !== 'redis:' && u.protocol !== 'rediss:') {
    throw new RespError(`unsupported cache URL scheme ${u.protocol}`);
  }
  const db = u.pathname.length > 1 ? Number(u.pathname.slice(1)) : 0;
  if (!Number.isInteger(db) || db < 0 || db > 15) throw new RespError('invalid database index in the cache URL');
  return {
    host: u.hostname.replace(/^\[|\]$/g, ''),
    port: u.port ? Number(u.port) : 6379,
    tls: u.protocol === 'rediss:',
    username: decodeURIComponent(u.username),
    password: decodeURIComponent(u.password),
    db,
  };
}

/** Encodes one command as a RESP array of bulk strings. */
export function encodeCommand(args: Array<string | Buffer>): Buffer {
  const parts: Buffer[] = [Buffer.from(`*${args.length}\r\n`)];
  for (const a of args) {
    const b = typeof a === 'string' ? Buffer.from(a) : a;
    parts.push(Buffer.from(`$${b.length}\r\n`), b, Buffer.from('\r\n'));
  }
  return Buffer.concat(parts);
}

const INCOMPLETE = Symbol('incomplete');

/**
 * Parses one reply at `offset`. Returns the reply and where the next one
 * starts, or INCOMPLETE when `buf` doesn't hold all of it yet. Errors come
 * back as RespError values (they answer one command, the stream goes on).
 */
export function parseReply(buf: Buffer, offset = 0): typeof INCOMPLETE | { value: Reply | RespError; next: number } {
  if (offset >= buf.length) return INCOMPLETE;
  const end = buf.indexOf('\r\n', offset);
  if (end < 0) return INCOMPLETE;
  const type = String.fromCharCode(buf[offset]!);
  const line = buf.toString('utf8', offset + 1, end);
  const after = end + 2;
  switch (type) {
    case '+':
      return { value: line, next: after };
    case '-':
      return { value: new RespError(line), next: after };
    case ':':
      return { value: Number(line), next: after };
    case '$': {
      const len = Number(line);
      if (len < 0) return { value: null, next: after };
      if (buf.length < after + len + 2) return INCOMPLETE;
      return { value: buf.subarray(after, after + len), next: after + len + 2 };
    }
    case '*': {
      const n = Number(line);
      if (n < 0) return { value: null, next: after };
      const items: Reply[] = [];
      let at = after;
      for (let i = 0; i < n; i++) {
        const r = parseReply(buf, at);
        if (r === INCOMPLETE) return INCOMPLETE;
        if (r.value instanceof RespError) return { value: r.value, next: r.next };
        items.push(r.value);
        at = r.next;
      }
      return { value: items, next: at };
    }
    default:
      throw new RespError(`unexpected reply type ${JSON.stringify(type)}`);
  }
}

export class RespClient {
  readonly endpoint: Endpoint;
  private readonly connectTimeoutMs: number;
  private readonly commandTimeoutMs: number;
  private socket: net.Socket | null = null;
  private buffer: Buffer = Buffer.alloc(0);
  private queue: Pending[] = [];

  constructor(opts: RespOptions) {
    this.endpoint = parseRedisUrl(opts.url);
    this.connectTimeoutMs = opts.connectTimeoutMs ?? 500;
    this.commandTimeoutMs = opts.commandTimeoutMs ?? 500;
  }

  /** Sends one command; resolves with its reply, rejects on an error reply, a timeout or a broken connection. */
  command(args: Array<string | Buffer>): Promise<Reply> {
    const socket = this.socket ?? this.connect();
    return this.enqueue(socket, args, false);
  }

  /** Drops the connection; outstanding commands are rejected. */
  close(): void {
    this.fail(new RespError('connection closed'));
  }

  private enqueue(socket: net.Socket, args: Array<string | Buffer>, setup: boolean): Promise<Reply> {
    return new Promise<Reply>((resolve, reject) => {
      const p: Pending = { resolve, reject, setup, timer: undefined };
      p.timer = setTimeout(() => this.fail(new RespError(`cache command timed out after ${this.commandTimeoutMs} ms`)), this.commandTimeoutMs);
      p.timer.unref?.();
      this.queue.push(p);
      socket.write(encodeCommand(args));
    });
  }

  private connect(): net.Socket {
    const { host, port, username, password, db } = this.endpoint;
    const socket = this.endpoint.tls ? tls.connect({ host, port, servername: net.isIP(host) ? undefined : host }) : net.connect({ host, port });
    socket.setNoDelay(true);
    socket.setTimeout(this.connectTimeoutMs, () => this.fail(new RespError(`cache connection to ${host}:${port} timed out`)));
    socket.once(this.endpoint.tls ? 'secureConnect' : 'connect', () => socket.setTimeout(0));
    socket.on('data', (chunk: Buffer) => this.onData(chunk));
    socket.on('error', (err) => this.fail(err));
    socket.on('close', () => {
      if (this.socket === socket) this.fail(new RespError('cache connection closed'));
    });
    this.socket = socket;
    this.buffer = Buffer.alloc(0);
    // Written before the first command; replies arrive first, in order.
    const swallow = () => {};
    if (password) this.enqueue(socket, username ? ['AUTH', username, password] : ['AUTH', password], true).catch(swallow);
    if (db) this.enqueue(socket, ['SELECT', String(db)], true).catch(swallow);
    return socket;
  }

  private onData(chunk: Buffer): void {
    this.buffer = this.buffer.length ? Buffer.concat([this.buffer, chunk]) : chunk;
    let offset = 0;
    try {
      for (;;) {
        const r = parseReply(this.buffer, offset);
        if (r === INCOMPLETE) break;
        offset = r.next;
        const p = this.queue.shift();
        if (!p) throw new RespError('reply without a command');
        clearTimeout(p.timer);
        if (r.value instanceof RespError) {
          p.reject(r.value);
          // A refused AUTH or SELECT leaves the connection useless.
          if (p.setup) throw r.value;
        } else {
          p.resolve(r.value);
        }
      }
    } catch (err) {
      this.fail(err as Error);
      return;
    }
    // Copy the rest so a large reply's buffer isn't kept alive by a slice.
    this.buffer = offset >= this.buffer.length ? Buffer.alloc(0) : Buffer.from(this.buffer.subarray(offset));
  }

  private fail(err: Error): void {
    const socket = this.socket;
    this.socket = null;
    this.buffer = Buffer.alloc(0);
    const queue = this.queue;
    this.queue = [];
    socket?.destroy();
    for (const p of queue) {
      clearTimeout(p.timer);
      p.reject(err);
    }
  }
}
