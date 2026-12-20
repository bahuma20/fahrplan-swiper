export interface Talk {
  id: string;
  title: string;
  eventUrl: string | null;
  track: string | null;
  room: string | null;
  roomUrl: string | null;
  assembly: string | null;
  assemblyUrl: string | null;
  abstract: string | null;
  description: string | null;
  tags: string[];
  speakers: { username: string | null; displayName: string; profileUrl: string | null }[];
  imageUrl: string | null;
}

export type Decision = 'like' | 'pass';
export type TalkKind = 'official' | 'assembly' | 'sos';

export const CATEGORY_LABELS: Record<TalkKind, string> = {
  official: 'Kuratierte Talks',
  assembly: 'Talks von Assemblies',
  sos: 'Self-organized-Sessions',
};

export interface TalkCategory {
  kind: TalkKind;
  total: number;
  seen: number;
}

export interface TalkTag {
  tag: string;
  total: number;
  seen: number;
}

export class RequestError extends Error {
  constructor(readonly status: number, message: string) {
    super(message);
  }
}

export async function request<T>(path: string, method = 'GET', body?: object): Promise<T> {
  const response = await fetch('/api/' + path, {
    method,
    headers: { 'X-Fahrplan': '1', ...(body && { 'Content-Type': 'application/json' }) },
    body: body && JSON.stringify(body),
    signal: AbortSignal.timeout(45_000),
  });
  const data = await response.json().catch(() => null);
  if (!response.ok || !data) {
    throw new RequestError(response.status, data?.message || 'Der Server antwortet gerade nicht korrekt.');
  }
  return data;
}
