const megabyte = 1024 * 1024;
const types = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp', heic: 'image/heic', heif: 'image/heif' };
const supported = ['image/jpeg', 'image/png', 'image/webp'];
const heicHint = '仅支持 JPG、PNG、WebP 照片；若为 iPhone 拍摄的 HEIC 原图，请在“设置 → 相机 → 格式”切换为“兼容性最佳”后重拍。';
export const photoAccept = [...supported, 'image/heic', 'image/heif'].join(',');

function jpeg(canvas, quality) {
    return new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
}

export async function decodeOrientedBitmap(file) {
    try {
        return await createImageBitmap(file, { imageOrientation: 'from-image' });
    } catch (error) {
        if (error instanceof TypeError) {
            return createImageBitmap(file);
        }
        throw error;
    }
}

export async function prepareTabletPhoto(file, { mobile = false } = {}) {
    if (!file) throw new Error('请选择要上传的照片。');
    const mime = file.type?.toLowerCase();
    const extension = /\.(jpe?g|png|webp|heic|heif)$/i.exec(file.name)?.[1].toLowerCase();
    const format = !mime || mime === 'application/octet-stream' ? extension : /^image\/(jpe?g|png|webp|heic|heif)$/.exec(mime)?.[1];
    // Some phone pickers label the original HEIC as JPEG.
    const heic = ['heic', 'heif'].some((kind) => format === kind || extension === kind);
    const type = types[format];
    if (!type) {
        throw new Error('请选择 JPEG、PNG、WebP、HEIC 或 HEIF 格式的照片。');
    }

    if ((file.size > (mobile ? 8 : 6) * megabyte || heic)
        && typeof createImageBitmap === 'function' && typeof document !== 'undefined') {
        const canvas = document.createElement('canvas');
        if (typeof canvas.toBlob === 'function') {
            let bitmap;
            try {
                bitmap = await decodeOrientedBitmap(file);
                const scale = Math.min(1, mobile
                    ? Math.sqrt((heic ? 12_000_000 : 8_000_000) / (bitmap.width * bitmap.height))
                    : 2048 / Math.max(bitmap.width, bitmap.height));
                canvas.width = Math.max(1, Math.round(bitmap.width * scale));
                canvas.height = Math.max(1, Math.round(bitmap.height * scale));
                const context = canvas.getContext('2d');
                context.fillStyle = '#fff';
                context.fillRect?.(0, 0, canvas.width, canvas.height);
                context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
                let blob = await jpeg(canvas, 0.86);
                if (blob?.size > 7.5 * megabyte) blob = await jpeg(canvas, 0.72);
                if (!blob?.size || blob.type !== 'image/jpeg' || blob.size > 8 * megabyte) throw new Error();
                const baseName = file.name.replace(/\.[^.]+$/, '') || '巡检照片';
                return new File([blob], baseName + '.jpg', { type: 'image/jpeg' });
            } catch {
                if (heic) throw new Error(heicHint);
                throw new Error('无法处理照片，请重拍或选择不超过 8 MB 的 JPEG、PNG 或 WebP 照片。');
            } finally {
                canvas.width = 0;
                canvas.height = 0;
                bitmap?.close?.();
            }
        }
    }

    if (heic) throw new Error(heicHint);
    if (!file.size) throw new Error('照片内容为空，请重新拍照。');
    if (file.size > 8 * megabyte) throw new Error('照片超过 8 MB，请降低拍摄分辨率后重试。');
    return file;
}
