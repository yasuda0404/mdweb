// アップロード前の画像の縮小。カメラの写真などそのままでは大きすぎるものを、長い辺 MAX_SIDE までにする。

const MAX_SIDE = 2400;
const RESIZABLE = ['image/jpeg', 'image/png', 'image/webp'];

function loadImage(file: File): Promise<HTMLImageElement> {
  return new Promise((resolve, reject) => {
    const url = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => {
      URL.revokeObjectURL(url);
      resolve(img);
    };
    img.onerror = () => {
      URL.revokeObjectURL(url);
      reject(new Error('画像を読めませんでした'));
    };
    img.src = url;
  });
}

/** 縮小した画像(縮小しなくてよければそのまま)。 */
export async function shrinkImage(file: File): Promise<File> {
  if (!RESIZABLE.includes(file.type)) return file;
  const img = await loadImage(file).catch(() => null);
  if (!img) return file;
  const side = Math.max(img.naturalWidth, img.naturalHeight);
  if (side <= MAX_SIDE) return file;
  const scale = MAX_SIDE / side;
  const canvas = document.createElement('canvas');
  canvas.width = Math.round(img.naturalWidth * scale);
  canvas.height = Math.round(img.naturalHeight * scale);
  const ctx = canvas.getContext('2d');
  if (!ctx) return file;
  ctx.imageSmoothingQuality = 'high';
  ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
  const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, file.type, file.type === 'image/png' ? undefined : 0.85));
  return blob ? new File([blob], file.name, { type: file.type, lastModified: Date.now() }) : file;
}

/** 貼り付けた画像(名前が image.png など)に、日時の名前を付ける。 */
export function nameForPasted(file: File): File {
  if (!/^image\.\w+$/i.test(file.name) && file.name !== '') return file;
  const ext = (file.type.split('/')[1] ?? 'png').replace('jpeg', 'jpg');
  const d = new Date();
  const pad = (n: number) => String(n).padStart(2, '0');
  const name = `image-${d.getFullYear()}${pad(d.getMonth() + 1)}${pad(d.getDate())}-${pad(d.getHours())}${pad(d.getMinutes())}${pad(d.getSeconds())}.${ext}`;
  return new File([file], name, { type: file.type });
}
