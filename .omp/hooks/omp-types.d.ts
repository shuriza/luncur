// Ambient type shims for OMP extension hooks.
//
// OMP runs these hooks with its own runtime (Bun), which resolves
// "@oh-my-pi/pi-coding-agent" from the global install. The project's
// typescript-language-server cannot see that package, so we declare the small
// surface we use here. This is type-only; it has no runtime effect.

declare module '@oh-my-pi/pi-coding-agent' {
    export interface ExecOptions {
        signal?: AbortSignal;
        timeout?: number;
        cwd?: string;
    }

    export interface ExecResult {
        stdout: string;
        stderr: string;
        code: number;
        killed: boolean;
    }

    export interface ToolCallEvent {
        toolName: string;
        input: Record<string, unknown>;
    }

    export interface ToolResultEvent {
        toolName: string;
        input: Record<string, unknown>;
        isError?: boolean;
        content: unknown[];
        details?: unknown;
    }

    export interface ExtensionUIContext {
        confirm(title: string, message: string): Promise<boolean>;
        notify(message: string, type?: string): void;
    }

    export interface ExtensionContext {
        cwd: string;
        hasUI: boolean;
        ui: ExtensionUIContext;
    }

    export interface ExtensionAPI {
        on(
            event: 'tool_call',
            handler: (
                event: ToolCallEvent,
                ctx: ExtensionContext,
            ) => unknown | Promise<unknown>,
        ): void;
        on(
            event: 'tool_result',
            handler: (
                event: ToolResultEvent,
                ctx: ExtensionContext,
            ) => unknown | Promise<unknown>,
        ): void;
        exec(
            command: string,
            args: string[],
            options?: ExecOptions,
        ): Promise<ExecResult>;
    }
}
