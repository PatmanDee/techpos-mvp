import { APP_PLATFORM, APP_VERSION } from './config';

/**
 * Calls to /api/v1 (ADR 0007). Errors arrive as RFC 9457 problem details;
 * the message shown is the problem's detail, its first validation error, or
 * its title.
 */
export class ApiError extends Error {
    override name = 'ApiError';

    constructor(
        readonly status: number,
        message: string,
        readonly problem: unknown,
    ) {
        super(message);
    }
}

type Options = {
    method?: 'GET' | 'POST';
    body?: unknown;
    token?: string;
};

export async function api<T>(
    baseUrl: string,
    path: string,
    options: Options = {},
): Promise<T> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-App-Platform': APP_PLATFORM,
        'X-App-Version': APP_VERSION,
    };

    if (options.body !== undefined) {
        headers['Content-Type'] = 'application/json';
    }

    if (options.token !== undefined) {
        headers.Authorization = `Bearer ${options.token}`;
    }

    const init: RequestInit = { method: options.method ?? 'GET', headers };

    if (options.body !== undefined) {
        init.body = JSON.stringify(options.body);
    }

    const response = await fetch(`${baseUrl.replace(/\/+$/, '')}${path}`, init);
    const text = await response.text();
    const json: unknown = text === '' ? null : JSON.parse(text);

    if (!response.ok) {
        throw new ApiError(
            response.status,
            problemMessage(json, response.status),
            json,
        );
    }

    return json as T;
}

function problemMessage(json: unknown, status: number): string {
    if (typeof json === 'object' && json !== null) {
        const problem = json as {
            detail?: unknown;
            title?: unknown;
            errors?: Record<string, unknown>;
        };
        const firstError = Object.values(problem.errors ?? {})[0];

        if (Array.isArray(firstError) && typeof firstError[0] === 'string') {
            return firstError[0];
        }

        if (typeof problem.detail === 'string') {
            return problem.detail;
        }

        if (typeof problem.title === 'string') {
            return problem.title;
        }
    }

    return `HTTP ${status}`;
}
