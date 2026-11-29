"""Export and check the official Detoxify unbiased-small checkpoint on a build host."""

import argparse
import hashlib
import json
from pathlib import Path

import numpy as np
import onnxruntime as ort
import torch
from detoxify import Detoxify
from transformers import AutoTokenizer

CHECKPOINT_SHA256 = "c8519128cfebd26936383f49411afb4bb94800cc3b59c10c28ca65afb5b95753"
INPUT_NAMES = ["input_ids", "attention_mask", "token_type_ids"]


class Classifier(torch.nn.Module):
    def __init__(self, model):
        super().__init__()
        self.model = model

    def forward(self, input_ids, attention_mask, token_type_ids):
        return self.model(
            input_ids=input_ids, attention_mask=attention_mask, token_type_ids=token_type_ids
        ).logits


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("checkpoint", type=Path)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    if hashlib.sha256(args.checkpoint.read_bytes()).hexdigest() != CHECKPOINT_SHA256:
        parser.error("The checkpoint does not match the published unbiased-small release.")

    torch.set_num_threads(1)
    detoxify = Detoxify("unbiased-small", checkpoint=str(args.checkpoint), device="cpu")
    model = Classifier(detoxify.model).eval()
    tokenizer = AutoTokenizer.from_pretrained(detoxify.tokenizer.name_or_path, use_fast=True)
    args.output.mkdir(parents=True, exist_ok=True)
    tokenizer.backend_tokenizer.save(str(args.output / "tokenizer.json"))

    model_path = args.output / "model.onnx"
    example = tokenizer("Sample edit.", return_tensors="pt")
    torch.onnx.export(
        model,
        tuple(example[name] for name in INPUT_NAMES),
        str(model_path),
        input_names=INPUT_NAMES,
        output_names=["logits"],
        dynamic_axes={name: {1: "tokens"} for name in INPUT_NAMES},
        opset_version=17,
        dynamo=False,
    )
    options = ort.SessionOptions()
    options.intra_op_num_threads = 1
    session = ort.InferenceSession(str(model_path), sess_options=options, providers=["CPUExecutionProvider"])
    samples = [
        "I corrected a typo and added a reference.",
        "You are a disgusting idiot and everybody hates you.",
        "The moderation report quotes an insult and explains why it was removed.",
        "Example of a multi-line edit.\n" * 40,
    ]
    for sample in samples:
        inputs = tokenizer(sample, return_tensors="np", truncation=True, max_length=384)
        logits = session.run(None, {name: inputs[name] for name in INPUT_NAMES})[0].reshape(-1)
        original = detoxify.tokenizer(sample, return_tensors="pt", truncation=True, max_length=384)
        with torch.inference_mode():
            expected = model(*(original[name] for name in INPUT_NAMES)).numpy().reshape(-1)
        np.testing.assert_allclose(logits, expected, atol=1e-4, rtol=1e-4)
    (args.output / "labels.json").write_text(json.dumps(detoxify.class_names) + "\n")
    print("ONNX scores matched the official checkpoint on all four sample edits.")


if __name__ == "__main__":
    main()
