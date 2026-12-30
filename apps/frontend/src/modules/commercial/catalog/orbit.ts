type Point = { x: number; y: number };

export interface SceneState {
  time: number;
  layer: number;
  pointer: Point;
}

export function sceneColors(canvas: HTMLCanvasElement) {
  const style = getComputedStyle(canvas);
  const ink = (token: string) => style.getPropertyValue(token).trim();
  return {
    accent: ink('--accent'),
    deep: ink('--accent-pressed'),
    light: ink('--on-accent'),
    base: ink('--surface'),
    line: ink('--accent-text'),
    text: ink('--text-1'),
  };
}

// A fixed star field avoids shimmering when the canvas is resized or paused.
const turn = 2 * Math.PI;
const stars = Array.from({ length: 96 }, (_, index) => {
  const angle = index * 2.399963;
  const distance = Math.sqrt((index + 1) / 96);
  return {
    x: Math.cos(angle) * distance * 290,
    y: Math.sin(angle) * distance * 216,
    size: 0.48 + (index % 5) * 0.19,
    phase: angle,
  };
});

function roundedPlane(corners: Point[]) {
  const path = new Path2D();
  const halfway = (p: Point, q: Point) => [(p.x + q.x) / 2, (p.y + q.y) / 2] as const;
  path.moveTo(...halfway(corners[3]!, corners[0]!));
  for (let i = 0; i < 4; i++) {
    const p = corners[i]!;
    const q = corners[(i + 1) % 4]!;
    const r = corners[(i + 3) % 4]!;
    path.lineTo(p.x + (r.x - p.x) * 0.1, p.y + (r.y - p.y) * 0.1);
    path.quadraticCurveTo(p.x, p.y, p.x + (q.x - p.x) * 0.1, p.y + (q.y - p.y) * 0.1);
  }
  path.closePath();
  return path;
}

export function drawScene(
  ctx: CanvasRenderingContext2D,
  { time, pointer, layer }: SceneState,
  palette: ReturnType<typeof sceneColors>,
  opaque: boolean,
) {
  const { width, height } = ctx.canvas;
  const { accent, deep, base, light, line, text } = palette;
  ctx.clearRect(0, 0, width, height);
  ctx.save();
  const scale = Math.min(width / 600, height / 460);
  ctx.translate(width / 2, height / 2);
  ctx.scale(scale, scale);

  function glow(x: number, y: number, size: number, color: string, alpha: number) {
    const bloom = ctx.createRadialGradient(x, y, 0, x, y, size);
    bloom.addColorStop(0, color);
    // The palette supplies opaque six-digit hex colors. Preserve the hue at
    // zero alpha, since canvas interpolates its gradient stops in straight RGB.
    bloom.addColorStop(1, `${color}00`);
    ctx.fillStyle = bloom;
    ctx.globalAlpha = alpha;
    ctx.fillRect(x - size, y - size, size * 2, size * 2);
  }
  function dot(x: number, y: number, size: number, color: string, alpha: number) {
    ctx.globalAlpha = alpha;
    ctx.fillStyle = color;
    ctx.beginPath();
    ctx.arc(x, y, size, 0, turn);
    ctx.fill();
  }

  if (!opaque) {
    glow(0, 0, 226, accent, 0.22);
    glow(-64, 24, 148, line, 0.15);
  }
  for (const star of stars) {
    const depth = star.size * 8;
    const alpha = 0.48 + 0.23 * Math.sin(time * 1.15 + star.phase);
    dot(star.x - depth * pointer.x, star.y - depth * pointer.y, star.size, line, alpha);
  }

  const orbit = (index: number, front: boolean) => {
    const radius = 266 - index * 18;
    const tilt = -0.32 + index * 0.71 + pointer.y * 0.06 + layer * 0.06;
    const phase = ((index ? 3.84 : 0.74) + time * (0.34 + index * 0.09)) % turn;
    const start = front ? 0 : Math.PI;
    ctx.save();
    ctx.rotate(tilt);
    const ry = 73 + index * 10 + 6 * Math.sin(time * 0.33 + index);
    ctx.beginPath();
    ctx.ellipse(0, 0, radius, ry, 0, start, start + Math.PI);
    ctx.strokeStyle = line;
    ctx.lineWidth = 1;
    ctx.globalAlpha = index ? 0.28 : 0.42;
    ctx.stroke();
    if (front === phase < Math.PI) {
      for (let i = 32; i > 0; i--) {
        const a = phase - i * 0.012;
        dot(Math.cos(a) * radius, Math.sin(a) * ry, 2 - i * 0.043, accent, (1 - i / 33) * 0.52);
      }
      const x = Math.cos(phase) * radius;
      const y = Math.sin(phase) * ry;
      if (!opaque) glow(x, y, 23, accent, 0.55);
      dot(x, y, 5, accent, 1);
      dot(x, y, 2.5, light, 1);
    }
    ctx.restore();
  };
  orbit(0, false);
  orbit(1, false);

  const azimuth = Math.PI / 4 + 0.12 * Math.sin(time * 0.45) + 0.17 * pointer.x + 0.12 * layer;
  const pitch = 0.5 + pointer.y * 0.09 + 0.028 * Math.sin(time * 0.75);
  const float = 4 * Math.sin(time * 1.33) + pointer.y * 7;
  const stackGap = 60 + 3.5 * Math.sin(time * 1.22);
  for (let index = 2; index >= 0; index--) {
    const selected = Math.max(0, 1 - Math.abs(index - layer));
    const altitude = (index - 1) * stackGap + float - selected * 7;
    const angle = azimuth + (index - 1) * 0.045 * Math.sin(time + 0.7);
    const project = (x: number, z: number): Point => {
      const depth = x * Math.sin(angle) + z * Math.cos(angle);
      const perspective = 1050 / (1050 - depth);
      return {
        x: (x * Math.cos(angle) - z * Math.sin(angle)) * perspective + pointer.x * (18 - index * 5),
        y: (altitude + pitch * depth) * perspective,
      };
    };
    const plate = (side: number) =>
      roundedPlane([
        project(-side, -side),
        project(side, -side),
        project(side, side),
        project(-side, side),
      ]);
    const surface = plate(110 + selected * 2);
    const edge = ctx.createLinearGradient(-153, 0, 153, 0);
    edge.addColorStop(0, accent);
    edge.addColorStop(0.48, deep);
    edge.addColorStop(0.5, accent);
    edge.addColorStop(1, line);
    ctx.save();
    ctx.translate(0, 9);
    ctx.fillStyle = edge;
    ctx.globalAlpha = opaque ? 1 : 0.5 + selected * 0.42;
    ctx.fill(surface);
    ctx.strokeStyle = line;
    ctx.lineWidth = 1.15;
    ctx.stroke(surface);
    ctx.restore();
    const face = ctx.createLinearGradient(-50, altitude - 88, 50, altitude + 88);
    face.addColorStop(0, line);
    face.addColorStop(0.54, accent);
    face.addColorStop(1, deep);
    ctx.fillStyle = base;
    ctx.globalAlpha = opaque ? 1 : 0.82;
    ctx.fill(surface);
    ctx.fillStyle = face;
    ctx.globalAlpha = 0.18 + 0.79 * selected;
    ctx.fill(surface);
    ctx.globalAlpha = 0.82;
    ctx.strokeStyle = selected > 0.55 ? light : line;
    ctx.lineWidth = 1.5;
    ctx.stroke(surface);

    ctx.save();
    ctx.clip(surface);
    ctx.strokeStyle = light;
    ctx.globalAlpha = 0.23;
    ctx.lineWidth = 1;
    for (const side of [94, 81, 68]) ctx.stroke(plate(side));
    const origin = project(0, 0);
    if (!opaque) glow(origin.x, origin.y, 84, light, 0.2 + selected * 0.2);
    for (let i = 0; i < 3; i++) {
      const a = time * (0.65 + i * 0.1) + (i * turn) / 3 + index;
      const p = project(90 * Math.cos(a), 90 * Math.sin(a));
      dot(p.x, p.y, 2.1, light, 0.95);
    }
    for (const radius of [31, 43, 54]) {
      ctx.beginPath();
      ctx.ellipse(origin.x, origin.y, radius, radius * pitch, 0, 0, turn);
      ctx.globalAlpha = 0.68;
      ctx.stroke();
    }
    dot(origin.x, origin.y, 8, light, 0.88);
    dot(origin.x, origin.y, 4, accent, 0.86);
    ctx.restore();

    for (const corner of [-1, 1]) {
      const p = project(107 * corner, -107 * corner);
      const x = origin.x + (p.x - origin.x) * 0.93;
      if (!opaque) glow(x, p.y, 19, accent, 0.62);
      dot(x, p.y, 3.2, light, 0.98);
      dot(x, p.y, 1.2, text, 0.35);
    }
  }
  orbit(1, true);
  orbit(0, true);
  ctx.restore();
}
