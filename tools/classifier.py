"""Tag classifier learned from the library's own preview frames. Started by the app (core/Classifier.php).

    train    learn one yes/no model per tag from tagged videos and marked frames
    predict  score one video and print JSON

The database is opened read-only; everything written goes to --data (under storage/, never in git).
"""
import argparse
import json
import os
import sqlite3
import sys
import time
from pathlib import Path

import numpy as np

MODEL = "google/siglip-base-patch16-224"
BATCH = 16


def arguments():
    p = argparse.ArgumentParser()
    p.add_argument("command", choices=["train", "predict"])
    p.add_argument("--db", required=True)
    p.add_argument("--thumbs", required=True)
    p.add_argument("--data", required=True)
    p.add_argument("--cache", required=True, help="where the vision model is downloaded to")
    p.add_argument("--category", default="Tags")
    p.add_argument("--media", type=int)
    p.add_argument("--min-videos", type=int, default=50)
    p.add_argument("--min-marked", type=int, default=20, help="marked videos that are enough on their own")
    return p.parse_args()


def connect(path):
    db = sqlite3.connect(f"file:{Path(path).as_posix()}?mode=ro", uri=True)
    db.create_collation("UNICODE_CI", lambda a, b: (a.casefold() > b.casefold()) - (a.casefold() < b.casefold()))
    return db


class Frames:
    """One vector per preview frame, cached per video until its previews change."""

    def __init__(self, args, gpu):
        self.thumbs = Path(args.thumbs)
        self.store = Path(args.data) / "frames.npz"
        self.done = dict(np.load(self.store)) if self.store.exists() else {}
        self.cache = args.cache
        self.gpu = gpu
        self.net = None
        self.added = 0

    def files(self, media_id):
        folder = self.thumbs / str(media_id)
        return sorted(folder.glob("*.jpg"), key=lambda f: int(f.stem) if f.stem.isdigit() else 0)

    def vectors(self, media_id):
        """Rows are in preview order (0.jpg, 1.jpg, ...). None when there are no previews."""
        files = self.files(media_id)
        if not files:
            return None
        key, stamp = str(media_id), f"at{media_id}"
        newest = max(f.stat().st_mtime for f in files)
        if key in self.done and len(self.done[key]) == len(files) and newest <= float(self.done.get(stamp, 0)):
            return self.done[key].astype(np.float32)
        rows = self.embed(files)
        self.done[key] = rows.astype(np.float16)
        self.done[stamp] = np.float64(time.time())
        self.added += 1
        return rows

    def embed(self, files):
        os.environ["HF_HOME"] = self.cache
        os.environ["HF_HUB_DISABLE_TELEMETRY"] = "1"
        if (Path(self.cache) / "hub").exists():
            os.environ["HF_HUB_OFFLINE"] = "1"  # already downloaded: do not go online
        import torch
        from PIL import Image
        from transformers import AutoImageProcessor, SiglipVisionModel

        if self.net is None:
            cuda = self.gpu and torch.cuda.is_available() and torch.cuda.mem_get_info()[0] > 2_000_000_000
            self.device, self.dtype = ("cuda", torch.float16) if cuda else ("cpu", torch.float32)
            self.processor = AutoImageProcessor.from_pretrained(MODEL)
            self.net = SiglipVisionModel.from_pretrained(MODEL, dtype=self.dtype).to(self.device).eval()
        parts = []
        for start in range(0, len(files), BATCH):
            images = []
            for f in files[start:start + BATCH]:
                try:
                    images.append(Image.open(f).convert("RGB"))
                except OSError:
                    images.append(Image.new("RGB", (224, 224)))
            pixels = self.processor(images=images, return_tensors="pt")["pixel_values"]
            with torch.inference_mode():
                out = self.net(pixel_values=pixels.to(self.device, self.dtype)).pooler_output.float()
            parts.append(torch.nn.functional.normalize(out, dim=1).cpu().numpy())
        return np.concatenate(parts)

    def save(self):
        if self.added:
            tmp = self.store.with_name("frames-new.npz")
            np.savez(tmp, **self.done)
            os.replace(tmp, self.store)
            self.added = 0


def unit(v):
    return v / np.maximum(np.linalg.norm(v, axis=-1, keepdims=True), 1e-9)


def sigmoid(z):
    return 1 / (1 + np.exp(-np.clip(z, -30, 30)))


def status(data, **values):
    tmp = Path(data) / "status-new.json"
    tmp.write_text(json.dumps(dict(values, updated=int(time.time()))), encoding="utf-8")
    os.replace(tmp, Path(data) / "status.json")


def read_examples(args):
    db = connect(args.db)
    tagged = db.execute(
        "SELECT mt.media_id, t.id, t.name FROM media_term mt JOIN term t ON t.id = mt.term_id "
        "JOIN category c ON c.id = t.category_id JOIN media m ON m.id = mt.media_id "
        "WHERE c.name = ? AND m.type = 'video' AND m.thumb_status = 1", (args.category,)).fetchall()
    videos, names = {}, {}
    for media_id, term_id, name in tagged:
        videos.setdefault(media_id, set()).add(term_id)
        names[term_id] = name
    times = {}
    for media_id, idx, at in db.execute("SELECT media_id, idx, time_sec FROM media_thumb ORDER BY media_id, idx"):
        times.setdefault(media_id, []).append(at)
    marks = {}
    for media_id, term_id, at in db.execute("SELECT media_id, term_id, time_sec FROM frame_tag"):
        near = [(abs(t - at), i) for i, t in enumerate(times.get(media_id, []))]
        if near and min(near)[0] <= 1.0:  # a mark whose frame no longer exists among the previews is left out
            marks.setdefault(term_id, {}).setdefault(media_id, set()).add(min(near)[1])
    return videos, names, marks


def train(args):
    from sklearn.linear_model import LogisticRegression

    data = Path(args.data)
    videos, names, marks = read_examples(args)
    frames = Frames(args, gpu=True)
    ids, per_video = [], {}
    for n, media_id in enumerate(sorted(videos), 1):
        rows = frames.vectors(media_id)
        if rows is not None:
            ids.append(media_id)
            per_video[media_id] = rows
        if n % 100 == 0 or n == len(videos):
            frames.save()
            status(data, state="running", stage="Reading previews", done=n, total=len(videos))
    frames.save()
    if len(ids) < 10:
        raise SystemExit("Not enough tagged videos with previews.")

    means = unit(np.stack([per_video[i].mean(0) for i in ids]))
    order = np.random.RandomState(7).permutation(len(ids))
    cut = int(len(ids) * 0.8)
    held = np.zeros(len(ids), bool)
    held[order[cut:]] = True
    rng = np.random.RandomState(11)

    def fit(term_id, y, use, marked):
        xs, ys = [], []
        for row, media_id in enumerate(ids):
            if not use[row]:
                continue
            chosen = marked.get(media_id)
            if chosen and y[row]:
                for i in chosen:
                    if i < len(per_video[media_id]):
                        xs.append(per_video[media_id][i])
                        ys.append(True)
            else:
                xs.append(means[row])
                ys.append(bool(y[row]))
                if marked and not y[row]:  # single frames of other videos, so single frames can be judged
                    frame = per_video[media_id]
                    xs.append(frame[rng.randint(len(frame))])
                    ys.append(False)
        return LogisticRegression(C=10, max_iter=3000, class_weight="balanced").fit(np.stack(xs), np.array(ys))

    def score(model, rows, per_frame):
        s = model.predict_proba(means[rows])[:, 1]
        if per_frame:
            s = np.maximum(s, [model.predict_proba(per_video[ids[r]])[:, 1].max() for r in rows])
        return s

    tags, weights, biases = [], [], []
    wanted = []
    for term_id in sorted(names):
        y = np.array([term_id in videos[i] for i in ids])
        marked = {m: f for m, f in marks.get(term_id, {}).items() if m in per_video}
        if y.sum() >= args.min_videos or (len(marked) >= args.min_marked and y.sum() >= args.min_marked):
            wanted.append((term_id, y, marked))
    for n, (term_id, y, marked) in enumerate(wanted, 1):
        status(data, state="running", stage="Learning tags", done=n - 1, total=len(wanted))
        per_frame = len(marked) >= 5
        use = marked if per_frame else {}
        learn = np.flatnonzero(~held)
        k = int(len(learn) * 0.8)
        probe_rows = learn[k:]
        probe_use = np.zeros(len(ids), bool)
        probe_use[learn[:k]] = True
        test_rows = np.flatnonzero(held)
        if y[probe_use].sum() < 3 or y[~held].sum() < 5 or (~y[probe_use]).sum() < 3:
            continue
        # the cut-off comes from videos the probe model did not see, the scores from videos neither step saw
        q = score(fit(term_id, y, probe_use, use), probe_rows, per_frame)
        truth = y[probe_rows]
        cuts = np.arange(0.1, 0.96, 0.05)
        f1 = np.array([2 * ((q >= c) & truth).sum() / max(1, (q >= c).sum() + truth.sum()) for c in cuts])
        threshold = float(np.median(cuts[f1 >= f1.max() - 1e-9]))  # several cut-offs can tie: take the middle one
        picked = score(fit(term_id, y, ~held, use), test_rows, per_frame) >= threshold
        right = int((picked & y[test_rows]).sum())
        final = fit(term_id, y, np.ones(len(ids), bool), use)
        weights.append(final.coef_[0].astype(np.float32))
        biases.append(float(final.intercept_[0]))
        tags.append({"id": term_id, "threshold": round(float(threshold), 2), "per_frame": per_frame,
                     "videos": int(y.sum()), "marked": len(marked),
                     "correct": round(right / max(1, int(picked.sum())), 3),
                     "found": round(right / max(1, int(y[test_rows].sum())), 3),
                     "chance": round(float(y[test_rows].mean()), 3)})

    if not tags:
        raise SystemExit(f"No tag has {args.min_videos} tagged videos yet (or {args.min_marked} videos with marked frames).")
    np.savez(data / "model.npz", w=np.stack(weights), b=np.array(biases))
    (data / "model.json").write_text(json.dumps({"trained": int(time.time()), "videos": len(ids), "tags": tags}), encoding="utf-8")
    status(data, state="done", stage="Finished", done=len(wanted), total=len(wanted))


def predict(args):
    data = Path(args.data)
    info = json.loads((data / "model.json").read_text(encoding="utf-8"))
    model = np.load(data / "model.npz")
    frames = Frames(args, gpu=False)  # one video is quick on the processor and leaves the graphics card alone
    rows = frames.vectors(args.media)
    if rows is None:
        raise SystemExit("This video has no previews.")
    frames.save()
    mean = unit(rows.mean(0))
    out = []
    for tag, w, b in zip(info["tags"], model["w"], model["b"]):
        each = sigmoid(rows @ w + b)
        sure = float(sigmoid(mean @ w + b))
        if tag["per_frame"]:
            sure = max(sure, float(each.max()))
        if sure >= min(tag["threshold"], 0.5):
            out.append({"id": tag["id"], "sure": round(sure, 3), "likely": sure >= tag["threshold"], "frame": int(each.argmax())})
    print(json.dumps(sorted(out, key=lambda t: -t["sure"])))


def main():
    args = arguments()
    Path(args.data).mkdir(parents=True, exist_ok=True)
    if args.command == "predict":
        return predict(args)
    try:
        train(args)
    except SystemExit as e:
        status(args.data, state="failed", stage=str(e))
        raise
    except Exception as e:
        status(args.data, state="failed", stage=f"{type(e).__name__}: {e}"[:300])
        raise


if __name__ == "__main__":
    sys.exit(main())
