"""The voice-window file format (bin/voice_windows.py), without the model."""
import importlib.util
from pathlib import Path

import numpy as np

_spec = importlib.util.spec_from_file_location(
    "voice_windows", Path(__file__).resolve().parents[2] / "bin" / "voice_windows.py")
vw = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(vw)


def test_round_trip(tmp_path):
    speech = np.array([1, 1, 0, 1], dtype=bool)
    starts = np.array([0.0, 1.0], dtype=np.float32)
    vectors = np.eye(2, 192, dtype=np.float32)
    vw.write_windows(tmp_path / "w.bin", speech, starts, vectors)
    s, st, v = vw.read_windows(tmp_path / "w.bin")
    assert s.tolist() == [True, True, False, True] and st.tolist() == [0.0, 1.0] and np.allclose(v, vectors)
    assert (tmp_path / "w.bin").read_bytes()[:6] == b"RSVW1\n"


def test_no_windows(tmp_path):
    vw.write_windows(tmp_path / "w.bin", np.zeros(5, bool), np.zeros(0, np.float32), np.zeros((0, 192), np.float32))
    s, st, v = vw.read_windows(tmp_path / "w.bin")
    assert len(s) == 5 and len(st) == 0 and v.shape == (0, 192)


def test_batches_stay_below_the_slow_size():
    # Measured 2026-12-18 on CPU (torch 2.15): 8 windows a batch take 16 ms each and
    # peak at 0.86 GB; 16 take 830 ms each and peak at 3.3 GB.
    assert vw.BATCH <= 8
