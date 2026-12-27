import type { SnapsayApiClient } from '@shared/api';
import { SnapsayApiError } from '@shared/errors';
import type {
  CompletedPartDescriptor,
  CompleteSessionResponse,
  MediaKind,
  MediaSource,
} from '@shared/types';

export interface UploadJobOptions {
  file: Blob;
  kind: MediaKind;
  source: MediaSource;
  contextType: string;
  contextId: number;
  uploadTicket: string;
  durationMs?: number | null;
  altText?: string;
  waveformPeaks?: number[] | null;
  resumeSession?: {
    sessionUuid: string;
    sessionToken: string;
    chunkSize: number;
  };
  signal?: AbortSignal;
  maxRetries?: number;
  backoffBaseMs?: number;
  onSessionCreated?: (session: { sessionUuid: string; sessionToken: string; chunkSize: number }) => void;
  onProgress?: (percent: number) => void;
}

export class UploadAbortedError extends Error {
  constructor() {
    super('Upload aborted');
    this.name = 'UploadAbortedError';
  }
}

export async function uploadFileInChunks(
  api: SnapsayApiClient,
  options: UploadJobOptions,
): Promise<CompleteSessionResponse> {
  const {
    file,
    kind,
    source,
    contextType,
    contextId,
    uploadTicket,
    durationMs = null,
    altText = '',
    waveformPeaks = null,
    signal,
    maxRetries = 3,
    backoffBaseMs = 400,
    onSessionCreated,
    onProgress,
  } = options;

  const totalSize = file.size;
  let sessionUuid = '';
  let sessionToken = '';
  let strategy: 'chunked' | 'presigned' = 'chunked';
  let chunkSize = 1048576;
  let offset = 0;
  let resumed = false;

  if (options.resumeSession) {
    try {
      const status = await api.getSessionStatus(
        options.resumeSession.sessionUuid,
        options.resumeSession.sessionToken,
      );
      if (status.status === 'open') {
        sessionUuid = options.resumeSession.sessionUuid;
        sessionToken = options.resumeSession.sessionToken;
        strategy = status.strategy;
        chunkSize = status.chunk_size || options.resumeSession.chunkSize;
        offset = status.received_bytes;
        resumed = true;
      }
    } catch {
      // Previous session expired or missing; start a fresh session below.
    }
  }

  if (!resumed) {
    const created = await api.createSession({
      upload_ticket: uploadTicket,
      context_type: contextType,
      context_id: contextId,
      kind,
      source,
      declared_mime: file.type || 'application/octet-stream',
      declared_size: totalSize,
      declared_duration_ms: durationMs,
    });
    sessionUuid = created.session_uuid;
    sessionToken = created.session_token;
    strategy = created.strategy;
    chunkSize = created.chunk_size;
    offset = created.received_bytes;
    onSessionCreated?.({ sessionUuid, sessionToken, chunkSize });
  }

  if (strategy === 'presigned') {
    const completedParts = await uploadPresignedParts({
      api,
      file,
      totalSize,
      chunkSize,
      sessionUuid,
      sessionToken,
      maxRetries,
      backoffBaseMs,
      signal,
      onProgress,
    });

    if (signal?.aborted) {
      void api.abortSession(sessionUuid, sessionToken).catch(() => undefined);
      throw new UploadAbortedError();
    }

    const completed = await api.completeSession(
      sessionUuid,
      sessionToken,
      {
        alt_text: altText,
        waveform_peaks: waveformPeaks,
        parts: completedParts,
      },
      signal,
    );
    onProgress?.(100);
    return completed;
  }

  let usePostFallback = false;

  const sendChunk = async (chunkOffset: number, blob: Blob) => {
    if (usePostFallback) {
      return api.uploadChunkPost(sessionUuid, sessionToken, chunkOffset, blob, signal);
    }
    try {
      return await api.uploadChunkPut(sessionUuid, sessionToken, chunkOffset, blob, signal);
    } catch (err) {
      // WAF / ModSecurity rejecting PUT or binary octet-stream -> switch seamlessly to POST multipart (E17).
      if (
        err instanceof SnapsayApiError &&
        (err.status === 405 || (err.status === 403 && !err.code.startsWith('snapsay_')))
      ) {
        usePostFallback = true;
        return api.uploadChunkPost(sessionUuid, sessionToken, chunkOffset, blob, signal);
      }
      throw err;
    }
  };

  while (offset < totalSize) {
    if (signal?.aborted) {
      void api.abortSession(sessionUuid, sessionToken).catch(() => undefined);
      throw new UploadAbortedError();
    }

    const end = Math.min(offset + chunkSize, totalSize);
    const slice = file.slice(offset, end);

    let attempt = 0;
    while (true) {
      try {
        const progress = await sendChunk(offset, slice);
        offset = progress.received_bytes;
        onProgress?.(Math.min(99, Math.round((offset / totalSize) * 100)));
        break;
      } catch (err) {
        if (signal?.aborted || (err instanceof Error && err.name === 'AbortError')) {
          void api.abortSession(sessionUuid, sessionToken).catch(() => undefined);
          throw new UploadAbortedError();
        }

        // Exact offset resume on 409 snapsay_offset_mismatch.
        if (
          err instanceof SnapsayApiError &&
          err.status === 409 &&
          err.code === 'snapsay_offset_mismatch' &&
          typeof err.data.expected_offset === 'number'
        ) {
          offset = err.data.expected_offset;
          break;
        }

        const isRetryable =
          !(err instanceof SnapsayApiError) || err.status >= 500 || err.status === 408;

        if (!isRetryable || attempt >= maxRetries) {
          throw err;
        }

        attempt += 1;
        await sleep(backoffBaseMs * Math.pow(2, attempt - 1));

        // Re-sync server offset before retrying after a dropped connection.
        try {
          const status = await api.getSessionStatus(sessionUuid, sessionToken);
          if (status.received_bytes !== offset) {
            offset = status.received_bytes;
            break;
          }
        } catch {
          // Proceed with retry at current offset.
        }
      }
    }
  }

  if (signal?.aborted) {
    void api.abortSession(sessionUuid, sessionToken).catch(() => undefined);
    throw new UploadAbortedError();
  }

  const completed = await api.completeSession(
    sessionUuid,
    sessionToken,
    {
      alt_text: altText,
      waveform_peaks: waveformPeaks,
    },
    signal,
  );
  onProgress?.(100);
  return completed;
}

async function uploadPresignedParts(params: {
  api: SnapsayApiClient;
  file: Blob;
  totalSize: number;
  chunkSize: number;
  sessionUuid: string;
  sessionToken: string;
  maxRetries: number;
  backoffBaseMs: number;
  signal?: AbortSignal;
  onProgress?: (percent: number) => void;
}): Promise<CompletedPartDescriptor[]> {
  const {
    api,
    file,
    totalSize,
    chunkSize,
    sessionUuid,
    sessionToken,
    maxRetries,
    backoffBaseMs,
    signal,
    onProgress,
  } = params;

  const partCount = Math.max(1, Math.ceil(totalSize / chunkSize));
  const completed: CompletedPartDescriptor[] = [];
  let uploadedBytes = 0;

  for (let batchStart = 1; batchStart <= partCount; batchStart += 50) {
    if (signal?.aborted) {
      void api.abortSession(sessionUuid, sessionToken).catch(() => undefined);
      throw new UploadAbortedError();
    }

    const batchEnd = Math.min(partCount, batchStart + 49);
    const numbers: number[] = [];
    for (let n = batchStart; n <= batchEnd; n += 1) {
      numbers.push(n);
    }

    const signed = await api.signPresignedParts(sessionUuid, sessionToken, numbers, signal);
    const urlByPart = new Map<number, string>();
    for (const item of signed.parts) {
      urlByPart.set(item.part_number, item.url);
    }

    for (const partNumber of numbers) {
      if (signal?.aborted) {
        void api.abortSession(sessionUuid, sessionToken).catch(() => undefined);
        throw new UploadAbortedError();
      }

      const partUrl = urlByPart.get(partNumber);
      if (!partUrl) {
        throw new SnapsayApiError(
          500,
          'snapsay_missing_part_url',
          `Missing presigned URL for part ${partNumber}.`,
          {},
        );
      }

      const start = (partNumber - 1) * chunkSize;
      const end = Math.min(start + chunkSize, totalSize);
      const slice = file.slice(start, end);

      let attempt = 0;
      while (true) {
        try {
          const { etag } = await api.uploadPresignedPart(partUrl, slice, signal);
          completed.push({ part_number: partNumber, etag });
          uploadedBytes += end - start;
          onProgress?.(Math.min(99, Math.round((uploadedBytes / totalSize) * 100)));
          break;
        } catch (err) {
          if (signal?.aborted || (err instanceof Error && err.name === 'AbortError')) {
            void api.abortSession(sessionUuid, sessionToken).catch(() => undefined);
            throw new UploadAbortedError();
          }

          const isRetryable =
            !(err instanceof SnapsayApiError) || err.status >= 500 || err.status === 408;
          if (!isRetryable || attempt >= maxRetries) {
            throw err;
          }

          attempt += 1;
          await sleep(backoffBaseMs * Math.pow(2, attempt - 1));
        }
      }
    }
  }

  return completed;
}

function sleep(ms: number): Promise<void> {
  return new Promise((resolve) => {
    setTimeout(resolve, ms);
  });
}
