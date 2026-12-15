#!/usr/bin/env python3
"""
Drives the real `bin/zendtop` interactive TUI inside a real macOS PTY
(exercising ext-terminal / Io\Terminal natively), parses every emitted
24-bit TrueColor ANSI escape sequence, and renders:
  - demo/screen-1-flamegraph.png
  - demo/screen-2-memory.png
  - demo/screen-3-sql-n1.png
  - demo/screen-4-diff.png
  - demo/zendtop-demo.mp4  (crisp 1080p-grade 30fps H.264 video)
  - demo/zendtop-demo.gif  (palette-optimized GitHub/X GIF)
"""

from __future__ import annotations

import fcntl
import os
import pty
import re
import select
import shutil
import struct
import subprocess
import tempfile
import termios
import time
from PIL import Image, ImageDraw, ImageFont

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DEMO_DIR = os.path.join(ROOT, "demo")
BIN = os.path.join(ROOT, "bin", "zendtop")

COLS = 128
ROWS = 32

DEFAULT_FG = (230, 237, 243)
DEFAULT_BG = (13, 17, 23)


class AnsiScreen:
    def __init__(self, cols: int, rows: int):
        self.cols = cols
        self.rows = rows
        self.reset()

    def reset(self):
        self.grid = [[(" ", DEFAULT_FG, DEFAULT_BG, False) for _ in range(self.cols)] for _ in range(self.rows)]
        self.cx = 0
        self.cy = 0
        self.fg = DEFAULT_FG
        self.bg = DEFAULT_BG
        self.bold = False
        self.title = "zendtop"

    def feed(self, text: str):
        i = 0
        n = len(text)
        while i < n:
            ch = text[i]
            if ch == "\x1b":
                if i + 1 < n and text[i + 1] == "[":
                    # CSI sequence
                    j = i + 2
                    while j < n and not ("@" <= text[j] <= "~"):
                        j += 1
                    if j < n:
                        self._handle_csi(text[i + 2 : j], text[j])
                        i = j + 1
                        continue
                elif i + 1 < n and text[i + 1] == "]":
                    # OSC sequence (title)
                    j = i + 2
                    while j < n and text[j] != "\x07" and not (text[j] == "\x1b" and j + 1 < n and text[j + 1] == "\\"):
                        j += 1
                    osc = text[i + 2 : j]
                    if osc.startswith("0;") or osc.startswith("2;"):
                        self.title = osc[2:]
                    i = j + (2 if j < n and text[j] == "\x1b" else 1)
                    continue
                i += 1
                continue
            elif ch == "\r":
                self.cx = 0
            elif ch == "\n":
                self.cy = min(self.rows - 1, self.cy + 1)
            elif ch >= " ":
                if 0 <= self.cy < self.rows and 0 <= self.cx < self.cols:
                    self.grid[self.cy][self.cx] = (ch, self.fg, self.bg, self.bold)
                self.cx += 1
            i += 1

    def _handle_csi(self, params: str, cmd: str):
        if params.startswith("?"):
            return
        parts = [int(p) if p.isdigit() else 0 for p in params.split(";")] if params else [0]
        if cmd in ("H", "f"):
            row = (parts[0] if len(parts) >= 1 and parts[0] > 0 else 1) - 1
            col = (parts[1] if len(parts) >= 2 and parts[1] > 0 else 1) - 1
            self.cy = max(0, min(self.rows - 1, row))
            self.cx = max(0, min(self.cols - 1, col))
        elif cmd == "J":
            if parts[0] in (2, 3):
                for r in range(self.rows):
                    for c in range(self.cols):
                        self.grid[r][c] = (" ", DEFAULT_FG, DEFAULT_BG, False)
        elif cmd == "K":
            for c in range(self.cx, self.cols):
                self.grid[self.cy][c] = (" ", DEFAULT_FG, DEFAULT_BG, False)
        elif cmd == "m":
            k = 0
            while k < len(parts):
                p = parts[k]
                if p == 0:
                    self.fg = DEFAULT_FG
                    self.bg = DEFAULT_BG
                    self.bold = False
                elif p == 1:
                    self.bold = True
                elif p == 2:
                    self.bold = False
                elif p == 38 and k + 4 < len(parts) and parts[k + 1] == 2:
                    self.fg = (parts[k + 2], parts[k + 3], parts[k + 4])
                    k += 4
                elif p == 48 and k + 4 < len(parts) and parts[k + 1] == 2:
                    self.bg = (parts[k + 2], parts[k + 3], parts[k + 4])
                    k += 4
                k += 1


def load_fonts():
    reg_candidates = [
        "/Users/pratikbhujel/Library/Fonts/JetBrainsMonoNL-Regular.ttf",
        "/System/Library/Fonts/Menlo.ttc",
    ]
    bold_candidates = [
        "/Users/pratikbhujel/Library/Fonts/JetBrainsMonoNL-SemiBold.ttf",
        "/Users/pratikbhujel/Library/Fonts/JetBrainsMonoNL-Regular.ttf",
        "/System/Library/Fonts/Menlo.ttc",
    ]
    reg = next(p for p in reg_candidates if os.path.exists(p))
    bold = next(p for p in bold_candidates if os.path.exists(p))
    return ImageFont.truetype(reg, 17), ImageFont.truetype(bold, 17), ImageFont.truetype(bold, 14)


FONT_REG, FONT_BOLD, FONT_UI = load_fonts()
CELL_W = 10
CELL_H = 22
PAD_X = 16
PAD_Y = 14
TITLEBAR_H = 40
OUTER_PAD = 28

WIN_W = COLS * CELL_W + PAD_X * 2
WIN_H = TITLEBAR_H + ROWS * CELL_H + PAD_Y * 2
IMG_W = (WIN_W + OUTER_PAD * 2 + 1) & ~1
IMG_H = (WIN_H + OUTER_PAD * 2 + 1) & ~1


def build_backdrop() -> Image.Image:
    bg = Image.new("RGB", (IMG_W, IMG_H), (9, 12, 18))
    draw = ImageDraw.Draw(bg)
    # Subtle radial vignette gradient
    for y in range(IMG_H):
        t = y / max(1, IMG_H - 1)
        r = int(16 + (8 - 16) * t)
        g = int(20 + (11 - 20) * t)
        b = int(32 + (17 - 32) * t)
        draw.line([(0, y), (IMG_W, y)], fill=(r, g, b))

    # Window frame + subtle border
    x0, y0 = OUTER_PAD, OUTER_PAD
    x1, y1 = x0 + WIN_W, y0 + WIN_H
    draw.rounded_rectangle([x0 - 2, y0 - 2, x1 + 2, y1 + 2], radius=14, fill=(48, 54, 61))
    draw.rounded_rectangle([x0, y0, x1, y1], radius=12, fill=DEFAULT_BG)
    # Title bar
    draw.rounded_rectangle([x0, y0, x1, y0 + TITLEBAR_H + 10], radius=12, fill=(22, 27, 34))
    draw.rectangle([x0, y0 + TITLEBAR_H - 1, x1, y0 + TITLEBAR_H + 10], fill=DEFAULT_BG)
    draw.line([(x0, y0 + TITLEBAR_H - 1), (x1, y0 + TITLEBAR_H - 1)], fill=(48, 54, 61))
    # macOS traffic lights
    cy = y0 + TITLEBAR_H // 2
    for idx, col in enumerate([(255, 95, 86), (255, 189, 46), (39, 201, 63)]):
        cx = x0 + 22 + idx * 22
        draw.ellipse([cx - 6, cy - 6, cx + 6, cy + 6], fill=col)
    return bg


BACKDROP = build_backdrop()


def render_image(screen: AnsiScreen, caption: str | None = None) -> Image.Image:
    img = BACKDROP.copy()
    draw = ImageDraw.Draw(img)

    title_text = screen.title or "zendtop"
    bbox = draw.textbbox((0, 0), title_text, font=FONT_UI)
    tw = bbox[2] - bbox[0]
    draw.text((OUTER_PAD + (WIN_W - tw) // 2, OUTER_PAD + 11), title_text, font=FONT_UI, fill=(139, 148, 158))

    ox = OUTER_PAD + PAD_X
    oy = OUTER_PAD + TITLEBAR_H + PAD_Y

    for r in range(screen.rows):
        y = oy + r * CELL_H
        row = screen.grid[r]
        # Draw background runs fast
        c = 0
        while c < screen.cols:
            bg = row[c][2]
            end = c + 1
            while end < screen.cols and row[end][2] == bg:
                end += 1
            if bg != DEFAULT_BG:
                draw.rectangle([ox + c * CELL_W, y, ox + end * CELL_W, y + CELL_H], fill=bg)
            c = end

        # Draw text runs fast (group same fg+bold)
        c = 0
        while c < screen.cols:
            ch, fg, _, bold = row[c]
            if ch == " ":
                c += 1
                continue
            if ch in ("█", "░", "▏", "▌", "─", "│"):
                # Crisp vector primitives for block/bar/rule characters
                x = ox + c * CELL_W
                if ch == "█":
                    draw.rectangle([x, y + 3, x + CELL_W, y + CELL_H - 3], fill=fg)
                elif ch == "░":
                    draw.rectangle([x, y + 3, x + CELL_W, y + CELL_H - 3], fill=(38, 45, 58))
                elif ch == "▏":
                    draw.rectangle([x, y + 1, x + 2, y + CELL_H - 1], fill=fg)
                elif ch == "▌":
                    draw.rectangle([x, y + 2, x + CELL_W // 2, y + CELL_H - 2], fill=fg)
                elif ch == "─":
                    draw.line([(x, y + CELL_H // 2), (x + CELL_W, y + CELL_H // 2)], fill=fg, width=1)
                elif ch == "│":
                    draw.line([(x + CELL_W // 2, y), (x + CELL_W // 2, y + CELL_H)], fill=fg, width=1)
                c += 1
                continue

            font = FONT_BOLD if bold else FONT_REG
            draw.text((ox + c * CELL_W, y + 2), ch, font=font, fill=fg)
            c += 1

    if caption:
        # Subtle pill caption at bottom-right outside terminal content
        cb = draw.textbbox((0, 0), caption, font=FONT_UI)
        cw = cb[2] - cb[0] + 24
        ch_h = 26
        cx0 = OUTER_PAD + WIN_W - cw - 12
        cy0 = OUTER_PAD + 7
        draw.rounded_rectangle([cx0, cy0, cx0 + cw, cy0 + ch_h], radius=13, fill=(31, 111, 235))
        draw.text((cx0 + 12, cy0 + 4), caption, font=FONT_UI, fill=(255, 255, 255))

    return img


def run_pty_session(argv: list[str], script: list[tuple[bytes | None, float, str | None, str | None]], frames: list[tuple[Image.Image, float]]):
    """
    Runs argv inside a real PTY with COLS x ROWS so ext-terminal (Io\Terminal) activates natively.
    Each step is (key_bytes_or_None, hold_seconds, caption, optional_screenshot_name).
    """
    master_fd, slave_fd = pty.openpty()
    winsize = struct.pack("HHHH", ROWS, COLS, 0, 0)
    fcntl.ioctl(slave_fd, termios.TIOCSWINSZ, winsize)

    env = os.environ.copy()
    env["TERM"] = "xterm-256color"
    env["COLORTERM"] = "truecolor"
    env["COLUMNS"] = str(COLS)
    env["LINES"] = str(ROWS)

    proc = subprocess.Popen(
        argv,
        stdin=slave_fd,
        stdout=slave_fd,
        stderr=slave_fd,
        env=env,
        cwd=ROOT,
        close_fds=True,
    )
    os.close(slave_fd)

    screen = AnsiScreen(COLS, ROWS)

    def drain(timeout: float = 0.25):
        deadline = time.monotonic() + timeout
        buf = b""
        while time.monotonic() < deadline:
            r, _, _ = select.select([master_fd], [], [], 0.03)
            if r:
                try:
                    chunk = os.read(master_fd, 65536)
                    if not chunk:
                        break
                    buf += chunk
                    deadline = time.monotonic() + 0.06
                except OSError:
                    break
        if buf:
            screen.feed(buf.decode("utf-8", errors="replace"))

    drain(0.6)

    for key_bytes, hold_sec, caption, shot_name in script:
        if key_bytes is not None:
            os.write(master_fd, key_bytes)
            drain(0.25)
        img = render_image(screen, caption)
        frames.append((img, hold_sec))
        if shot_name:
            img.save(os.path.join(DEMO_DIR, shot_name))

    try:
        os.write(master_fd, b"q")
        proc.wait(timeout=3)
    except Exception:
        proc.kill()
    finally:
        os.close(master_fd)


def build_typing_intro(command: str, frames: list[tuple[Image.Image, float]]):
    screen = AnsiScreen(COLS, ROWS)
    screen.title = "zsh — zendtop"
    prompt = "\x1b[38;2;52;211;153m➜\x1b[0m \x1b[38;2;121;192;255mzendtop\x1b[0m $ "
    for idx in range(0, len(command) + 1, 2):
        screen.reset()
        screen.title = "zsh — zendtop"
        screen.feed("\x1b[2;2H" + prompt + command[:idx] + "▌")
        frames.append((render_image(screen, "Zero-config Zend Observer"), 0.07))
    screen.reset()
    screen.title = "zsh — zendtop"
    screen.feed("\x1b[2;2H" + prompt + command)
    screen.feed("\x1b[4;2H\x1b[38;2;139;148;158mRendered 300 orders (79963 bytes)\x1b[0m")
    screen.feed("\x1b[5;2H\x1b[38;2;52;211;153mCaptured 8,752 calls + 2,144 PDO SQL queries in 28.25ms (ext-terminal active)\x1b[0m")
    frames.append((render_image(screen, "Zero-config Zend Observer"), 1.2))


def main():
    os.makedirs(DEMO_DIR, exist_ok=True)
    slow_ztp = os.path.join(DEMO_DIR, "slow.ztp")
    fast_ztp = os.path.join(DEMO_DIR, "fast.ztp")

    frames: list[tuple[Image.Image, float]] = []

    # Scene 1: CLI intro
    build_typing_intro("zendtop run -- php examples/demo_slow.php", frames)

    # Scene 2-4: Live PTY session on slow.ztp (Flamegraph -> Zoom -> Memory -> Hotspots -> SQL N+1)
    run_pty_session(
        [BIN, "view", slow_ztp],
        [
            (None, 1.4, "1/4 Interactive Flamegraph", "screen-1-flamegraph.png"),
            (b"\x1b[B", 0.5, "1/4 Navigate Call Tree", None),
            (b"\r", 1.1, "1/4 Zoom Into OrderDashboardService", None),
            (b"m", 1.7, "1/4 Memory Allocation Flamegraph", "screen-2-memory.png"),
            (b"m", 0.4, "1/4 Back to Time Mode", None),
            (b"\x1b", 0.5, "1/4 Reset Zoom", None),
            (b"2", 1.2, "2/4 Hotspots (Self Time)", None),
            (b"\x1b[B", 0.4, "2/4 Hotspots", None),
            (b"s", 0.6, "2/4 Sort by Incl Time", None),
            (b"s", 1.0, "2/4 Sort by Self Memory", None),
            (b"3", 1.6, "3/4 Automatic SQL & N+1 Detective", "screen-3-sql-n1.png"),
            (b"\x1b[B", 0.7, "3/4 Inspect N+1 Callsites", None),
            (b"\x1b[B", 0.7, "3/4 Inspect N+1 Callsites", None),
            (b"\x1b[B", 1.1, "3/4 Inspect Customer N+1", None),
        ],
        frames,
    )

    # Scene 5: Live PTY Diff session (slow.ztp vs fast.ztp)
    build_typing_intro("zendtop diff demo/slow.ztp demo/fast.ztp", frames)
    run_pty_session(
        [BIN, "diff", slow_ztp, fast_ztp],
        [
            (None, 2.2, "4/4 Before vs After Diff (7.0x Faster)", "screen-4-diff.png"),
            (b"\x1b[B", 0.5, "4/4 Function-Level Deltas", None),
            (b"\x1b[B", 0.5, "4/4 Function-Level Deltas", None),
            (b"\x1b[B", 1.4, "4/4 PR-Ready Performance Proof", None),
        ],
        frames,
    )

    # Encode 30fps MP4 + optimized GIF via ffmpeg
    fps = 30
    tmp_frames = tempfile.mkdtemp(prefix="zendtop-frames-")
    try:
        frame_idx = 0
        for img, duration in frames:
            repeats = max(1, int(round(duration * fps)))
            base_path = os.path.join(tmp_frames, f"f_{frame_idx:05d}.png")
            img.save(base_path)
            for r in range(1, repeats):
                os.link(base_path, os.path.join(tmp_frames, f"f_{frame_idx + r:05d}.png"))
            frame_idx += repeats

        mp4_path = os.path.join(DEMO_DIR, "zendtop-demo.mp4")
        gif_path = os.path.join(DEMO_DIR, "zendtop-demo.gif")

        subprocess.run(
            [
                "ffmpeg", "-y", "-framerate", str(fps),
                "-i", os.path.join(tmp_frames, "f_%05d.png"),
                "-c:v", "libx264", "-pix_fmt", "yuv420p", "-crf", "18", "-movflags", "+faststart",
                mp4_path,
            ],
            check=True,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )

        # Palette-optimized crisp GIF (15fps, scaled cleanly to 960px wide for fast README/X loading)
        subprocess.run(
            [
                "ffmpeg", "-y", "-i", mp4_path,
                "-vf", "fps=12,scale=960:-1:flags=lanczos,split[s0][s1];[s0]palettegen=max_colors=128:stats_mode=diff[p];[s1][p]paletteuse=dither=bayer:bayer_scale=3",
                gif_path,
            ],
            check=True,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )

        print(f"Rendered {frame_idx} video frames ({frame_idx / fps:.1f}s)")
        print(f"MP4: {mp4_path} ({os.path.getsize(mp4_path) // 1024} KB)")
        print(f"GIF: {gif_path} ({os.path.getsize(gif_path) // 1024} KB)")
    finally:
        shutil.rmtree(tmp_frames, ignore_errors=True)


if __name__ == "__main__":
    main()
