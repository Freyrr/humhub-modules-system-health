"""Draws resources/module_image.png (256 x 256), in the style of the other
modules of the author: white flat icon on blue, one red accent.

A monitor with a heartbeat line; the red accent is the beat.

Usage, from the module root (Pillow needed):
    python tests/bin/make-module-image.py
"""
from pathlib import Path

from PIL import Image, ImageDraw

SIZE = 256
SCALE = 4  # drawn larger and reduced, for smooth edges
BLUE = (32, 94, 166)
WHITE = (255, 255, 255)
RED = (232, 93, 93)
OUT = Path(__file__).resolve().parents[2] / 'resources' / 'module_image.png'


def s(*values):
    return [v * SCALE for v in values]


img = Image.new('RGB', (SIZE * SCALE, SIZE * SCALE), BLUE)
d = ImageDraw.Draw(img)

# Screen: a white frame with a blue inside, and its stand.
d.rounded_rectangle(s(40, 52, 216, 176), radius=14 * SCALE, fill=WHITE)
d.rounded_rectangle(s(52, 64, 204, 164), radius=8 * SCALE, fill=BLUE)
d.rounded_rectangle(s(118, 176, 138, 198), radius=2 * SCALE, fill=WHITE)
d.rounded_rectangle(s(88, 196, 168, 208), radius=6 * SCALE, fill=WHITE)

# Heartbeat line across the screen.
line = [(60, 116), (96, 116), (108, 96), (122, 140), (138, 82), (150, 116), (196, 116)]
d.line([tuple(s(x, y)) for x, y in line], fill=WHITE, width=9 * SCALE, joint='curve')
for x, y in (line[0], line[-1]):
    d.ellipse(s(x - 4.5, y - 4.5, x + 4.5, y + 4.5), fill=WHITE)

# The beat: the red accent on the peak.
d.ellipse(s(138 - 14, 82 - 14, 138 + 14, 82 + 14), fill=WHITE)
d.ellipse(s(138 - 9, 82 - 9, 138 + 9, 82 + 9), fill=RED)

img.resize((SIZE, SIZE), Image.LANCZOS).save(OUT, optimize=True)
print('Written', OUT)
