export interface SnapsayErrorEnvelope {
  code?: string;
  message?: string;
  data?: Record<string, unknown>;
}

export class SnapsayApiError extends Error {
  public readonly status: number;
  public readonly code: string;
  public readonly data: Record<string, unknown>;

  constructor(
    status: number,
    code: string,
    message: string,
    data: Record<string, unknown> = {},
  ) {
    super(message);
    this.name = 'SnapsayApiError';
    this.status = status;
    this.code = code;
    this.data = data;
  }
}
