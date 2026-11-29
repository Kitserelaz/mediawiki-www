"""Serve Detoxify unbiased-small scores over a systemd-provided Unix socket."""

import json
import math
import os
from pathlib import Path
import socket
import sys
import time

import numpy as np
import onnxruntime as ort
from tokenizers import Tokenizer

MAX_FRAME = 65_536
MAX_TEXT_BYTES = 8192
CHANNELS = ("toxicity", "severe_toxicity", "insult", "threat", "identity_attack")


class Scorer:
    def __init__(self, model_dir):
        self.tokenizer = Tokenizer.from_file(str(model_dir / "tokenizer.json"))
        self.tokenizer.enable_truncation(max_length=384)
        labels = json.loads((model_dir / "labels.json").read_text())
        self.channel_ids = [labels.index(label) for label in CHANNELS]
        options = ort.SessionOptions()
        options.intra_op_num_threads = 1
        options.inter_op_num_threads = 1
        self.session = ort.InferenceSession(
            str(model_dir / "model.onnx"), sess_options=options, providers=["CPUExecutionProvider"]
        )

    def score(self, text):
        encoded = self.tokenizer.encode(text)
        inputs = {
            "input_ids": np.asarray([encoded.ids], dtype=np.int64),
            "attention_mask": np.asarray([encoded.attention_mask], dtype=np.int64),
            "token_type_ids": np.asarray([encoded.type_ids], dtype=np.int64),
        }
        logits = self.session.run(["logits"], inputs)[0][0]
        largest = float(np.max(logits[self.channel_ids]))
        return round(1000 / (1 + math.exp(-largest)))


def handle(connection, scorer):
    connection.settimeout(0.15)
    with connection.makefile("rb") as request:
        frame = request.readline(MAX_FRAME + 1)
    if len(frame) > MAX_FRAME or not frame.endswith(b"\n"):
        return
    payload = json.loads(frame)
    if not isinstance(payload, dict):
        return
    text = payload.get("text")
    if not isinstance(text, str) or not text.strip() or len(text.encode()) > MAX_TEXT_BYTES:
        return
    if time.time() >= float(payload["deadline"]):
        return
    result = {"model": "detoxify-unbiased-small", "score": scorer.score(text)}
    connection.sendall(json.dumps(result).encode() + b"\n")


def main():
    if os.environ.get("LISTEN_PID") != str(os.getpid()) or os.environ.get("LISTEN_FDS") != "1":
        raise RuntimeError("Expected one systemd socket.")
    scorer = Scorer(Path(sys.argv[1]))
    scorer.score("Warm up the inference runtime.")
    print("Ready to score edits with Detoxify unbiased-small.", flush=True)
    with socket.socket(fileno=3) as listener:
        while True:
            connection, _ = listener.accept()
            with connection:
                try:
                    handle(connection, scorer)
                except (OSError, UnicodeError, ValueError, TypeError, KeyError):
                    continue
                except Exception as error:
                    print(f"Scoring failed: {type(error).__name__}", file=sys.stderr, flush=True)


if __name__ == "__main__":
    main()
