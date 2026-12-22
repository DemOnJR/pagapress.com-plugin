"""Makes the published pictures from the big ones in build/shots/ (run.sh, shots.mjs).

    python demo/screenshots/publish.py                        .wordpress-org/: screenshots, icon and banner of the plugin page
    python demo/screenshots/publish.py ../pagapress-site/src/img     also the website's pictures and its share image

.wordpress-org/ goes to the assets/ folder of the plugin's SVN repository; it is never in the release zip. The order of
SCREENSHOTS is the order of the captions under "== Screenshots ==" in readme.txt.
"""
import sys
from pathlib import Path

from PIL import Image

ROOT = Path(__file__).resolve().parents[2]
SHOTS = ROOT / "build" / "shots"
WPORG = ROOT / ".wordpress-org"
SCREENSHOTS = ["checkout", "side-cart", "abandoned-carts", "email-sequence", "promotion-editor", "reports", "delivery-picker", "bump-editor"]
SITE = SCREENSHOTS + ["field-editor", "affiliates", "deliveries", "overview"]
SITE_PHONE = ["side-cart-phone"]  # Taken 390 wide: one size is enough.


def picture(name: str, width: int = 0) -> Image.Image:
    im = Image.open(SHOTS / f"{name}.png").convert("RGB")
    if width and im.width != width:
        im = im.resize((width, round(im.height * width / im.width)), Image.Resampling.LANCZOS)
    return im


def png(im: Image.Image, path: Path) -> None:
    # 256 colours are enough for screens and a third of the size.
    im.quantize(256, method=Image.Quantize.MEDIANCUT, dither=Image.Dither.NONE).save(path, optimize=True)
    print(f"{path.name:28} {im.width}x{im.height}  {path.stat().st_size // 1024} KB")


def wordpress_org() -> None:
    WPORG.mkdir(exist_ok=True)
    for number, name in enumerate(SCREENSHOTS, 1):
        png(picture(name, 1600), WPORG / f"screenshot-{number}.png")
    for size in (128, 256):
        picture("icon", size).save(WPORG / f"icon-{size}x{size}.png", optimize=True)
    for width, height in ((772, 250), (1544, 500)):
        im = picture("banner", width)
        assert im.size == (width, height), im.size
        im.save(WPORG / f"banner-{width}x{height}.png", optimize=True)


def website(folder: Path) -> None:
    folder.mkdir(parents=True, exist_ok=True)
    for name in SITE:
        for width, suffix in ((1600, ""), (800, "-800")):
            path = folder / f"{name}{suffix}.webp"
            picture(name, width).save(path, quality=86, method=6)
            print(f"{path.name:28} {path.stat().st_size // 1024} KB")
    for name in SITE_PHONE:
        picture(name, 780).save(folder / f"{name}.webp", quality=86, method=6)
    png(picture("share", 1200), folder / "share.png")


if __name__ == "__main__":
    wordpress_org()
    if len(sys.argv) > 1:
        website(Path(sys.argv[1]))
