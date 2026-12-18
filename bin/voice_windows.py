#!/usr/bin/env python3
"""Voice numbers for one video's audio: the `voice` stage's only Python.

    python3 bin/voice_windows.py <audio file> <output file>

Writes, for each second, whether it is speech (Silero VAD: at least half the
second), and for each 3-second window starting on a second that is at least
two-thirds speech, the 192 numbers SpeechBrain's ECAPA model gives that voice
(unit length). PHP reads the file (src/Analysis/Voice/VoiceWindows.php), all
little-endian:

    b"RSVW1\\n", uint32 header length, JSON header
    {"dims":192,"window":3,"hop":1,"count":K,"seconds":S},
    S bytes of speech marks (0 or 1), K float32 window starts (seconds),
    K x 192 float32 vectors.

The audio is decoded by ffmpeg and read in 10-minute pieces, so memory stays
flat on a 9-hour recording. No database, no S3, no decisions: see
experiments/voiceprint/ for where this came from.
"""
from __future__ import annotations

import json
import os
import struct
import subprocess
import sys
from pathlib import Path

import numpy as np

MAGIC = b"RSVW1\n"
RATE = 16000
DIMS = 192
WINDOW = 3
HOP = 1
PIECE_SECONDS = 600
BATCH = 8  # 16 or more is 50x slower on CPU and peaks over 3 GB (measured 2026-12-18)
MODEL = "speechbrain/spkrec-ecapa-voxceleb"
MODEL_DIR = Path(os.path.expanduser("~/.cache/rs-voice/ecapa"))


def write_windows(path, speech: np.ndarray, starts: np.ndarray, vectors: np.ndarray) -> None:
    speech = np.asarray(speech, dtype=bool)
    starts = np.asarray(starts, dtype="<f4")
    vectors = np.asarray(vectors, dtype="<f4").reshape(-1, DIMS)
    header = json.dumps({"dims": DIMS, "window": WINDOW, "hop": HOP,
                         "count": int(len(starts)), "seconds": int(len(speech))}).encode()
    tmp = Path(str(path) + ".tmp")
    with open(tmp, "wb") as fh:
        fh.write(MAGIC)
        fh.write(struct.pack("<I", len(header)))
        fh.write(header)
        fh.write(speech.astype(np.uint8).tobytes())
        fh.write(starts.tobytes())
        fh.write(vectors.tobytes())
    tmp.replace(path)


def read_windows(path) -> tuple[np.ndarray, np.ndarray, np.ndarray]:
    data = Path(path).read_bytes()
    if data[:len(MAGIC)] != MAGIC:
        raise ValueError(f"{path} is not a voice-window file")
    at = len(MAGIC)
    (length,) = struct.unpack("<I", data[at:at + 4])
    at += 4
    header = json.loads(data[at:at + length])
    at += length
    s, k, d = header["seconds"], header["count"], header["dims"]
    speech = np.frombuffer(data, np.uint8, s, at).astype(bool)
    at += s
    starts = np.frombuffer(data, "<f4", k, at)
    at += 4 * k
    vectors = np.frombuffer(data, "<f4", k * d, at).reshape(k, d)
    return speech, starts, vectors


def _pieces(audio_path: str):
    """The audio as 16 kHz mono float32, PIECE_SECONDS at a time."""
    proc = subprocess.Popen(
        ["ffmpeg", "-nostdin", "-loglevel", "error", "-i", audio_path, "-f", "f32le", "-ac", "1", "-ar", str(RATE), "-"],
        stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    size = PIECE_SECONDS * RATE * 4
    while True:
        chunk = proc.stdout.read(size)
        if not chunk:
            break
        yield np.frombuffer(chunk[: len(chunk) - len(chunk) % 4], "<f4")
    err = proc.stderr.read().decode(errors="replace")
    if proc.wait() != 0:
        raise RuntimeError(f"ffmpeg could not read {audio_path}: {err.strip()}")


def _speech_seconds(piece: np.ndarray, vad) -> np.ndarray:
    """One bool per second of the piece: speech covers at least half of it."""
    import torch
    from silero_vad import get_speech_timestamps

    seconds = int(np.ceil(len(piece) / RATE))
    covered = np.zeros(seconds)
    for seg in get_speech_timestamps(torch.from_numpy(piece.copy()), vad, sampling_rate=RATE):
        s, e = seg["start"] / RATE, seg["end"] / RATE
        for sec in range(int(s), min(seconds, int(np.ceil(e)))):
            covered[sec] += max(0.0, min(e, sec + 1) - max(s, sec))
    return covered >= 0.5


def windows(audio_path: str) -> tuple[np.ndarray, np.ndarray, np.ndarray]:
    import torch
    from silero_vad import load_silero_vad
    from speechbrain.inference.speaker import EncoderClassifier

    torch.set_num_threads(max(1, os.cpu_count() or 1))
    vad = load_silero_vad()
    ecapa = EncoderClassifier.from_hparams(source=MODEL, savedir=str(MODEL_DIR), run_opts={"device": "cpu"})
    length = WINDOW * RATE

    mask = np.zeros(0, dtype=bool)
    buf = np.zeros(0, dtype=np.float32)   # audio from second `buf_start` on
    buf_start = 0
    next_start = 0                        # the next window start to consider
    starts: list[float] = []
    vectors: list[np.ndarray] = []
    total = 0                             # samples read

    def emit(final: bool) -> None:
        nonlocal buf, buf_start, next_start
        duration = total / RATE
        pending: list[int] = []
        while next_start + WINDOW <= duration + 1e-9 and (final or next_start + WINDOW <= len(mask)):
            secs = mask[next_start:next_start + WINDOW]
            if len(secs) and secs.mean() >= 2 / 3:
                pending.append(next_start)
            next_start += HOP
        for i in range(0, len(pending), BATCH):
            chunk = np.stack([buf[(s - buf_start) * RATE:(s - buf_start) * RATE + length] for s in pending[i:i + BATCH]])
            with torch.no_grad():
                emb = ecapa.encode_batch(torch.from_numpy(chunk)).squeeze(1).cpu().numpy()
            vectors.append(emb)
            starts.extend(float(s) for s in pending[i:i + BATCH])
        # Keep only what later windows still need.
        drop = next_start - buf_start
        if drop > 0:
            buf = buf[drop * RATE:]
            buf_start = next_start

    for piece in _pieces(audio_path):
        # Speech marks for whole seconds only; a partial last second waits for the next piece.
        buf = np.concatenate([buf, piece])
        total += len(piece)
        whole = total // RATE
        first = len(mask)
        if whole > first:
            seg = buf[(first - buf_start) * RATE:(whole - buf_start) * RATE]
            mask = np.concatenate([mask, _speech_seconds(seg, vad)])
        emit(final=False)

    seconds = int(np.ceil(total / RATE))
    if seconds > len(mask):
        seg = buf[(len(mask) - buf_start) * RATE:]
        mask = np.concatenate([mask, _speech_seconds(seg, vad)])[:seconds]
    emit(final=True)

    out = np.vstack(vectors) if vectors else np.zeros((0, DIMS), dtype=np.float32)
    out = out / np.maximum(np.linalg.norm(out, axis=1, keepdims=True), 1e-9)
    return mask, np.array(starts, dtype=np.float32), out.astype(np.float32)


def main(argv: list[str]) -> int:
    if len(argv) != 2:
        print(__doc__.split("\n\n")[1], file=sys.stderr)
        return 2
    try:
        speech, starts, vectors = windows(argv[0])
        write_windows(argv[1], speech, starts, vectors)
    except Exception as e:  # noqa: BLE001 - the reason goes to PHP on stderr
        print(f"voice_windows: {e}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
