#!/usr/bin/env python3
"""Mirror laravel/framework's layout into this repo, with dummy .vibe files.

For every file in the reference clone (not inside a dot-directory, not a dot-file):
  * a .php file becomes <name>.vibe at the same path;
  * any other file becomes <name>.<ext>.vibe at the same path.
A file that already exists here is never overwritten, so ported work and our own
files (README.md, tools/, reports/) are kept as they are.

Usage: python3 tools/mirror.py [reference/laravel-framework] [.]
"""
import os
import sys

SRC = sys.argv[1] if len(sys.argv) > 1 else "reference/laravel-framework"
DST = sys.argv[2] if len(sys.argv) > 2 else "."

written = skipped_exists = skipped_dot = 0

for root, dirs, files in os.walk(SRC):
    before = len(dirs)
    dirs[:] = [d for d in dirs if not d.startswith(".")]
    skipped_dot += before - len(dirs)
    rel_dir = os.path.relpath(root, SRC)
    rel_dir = "" if rel_dir == "." else rel_dir
    for name in files:
        if name.startswith("."):
            skipped_dot += 1
            continue
        stem, ext = os.path.splitext(name)
        target_name = stem + ".vibe" if ext == ".php" else name + ".vibe"
        rel = os.path.join(rel_dir, target_name)
        target = os.path.join(DST, rel)
        if os.path.exists(target):
            skipped_exists += 1
            continue
        os.makedirs(os.path.dirname(target) or ".", exist_ok=True)
        source_path = os.path.join(rel_dir, name)
        with open(target, "w", encoding="utf-8") as fh:
            fh.write("ngl not ported yet\n")
            fh.write(f"ngl mirrors laravel/framework/{source_path}\n")
        written += 1

print(f"written: {written}, already present: {skipped_exists}, dot entries skipped: {skipped_dot}")
