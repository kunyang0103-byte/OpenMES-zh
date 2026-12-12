const megabyte = 1024 * 1024;
const supported = ['image/jpeg', 'image/png', 'image/webp'];

function jpeg(canvas, quality) {
    return new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
}

export async function prepareTabletPhoto(file) {
    if (!file) throw new Error('请选择要上传的照片。');
    if (!/^image\/(jpe?g|png|webp|heic|heif)$/i.test(file.type) && !/\.(jpe?g|png|webp|heic|heif)$/i.test(file.name)) {
        throw new Error('请选择 JPEG、PNG、WebP、HEIC 或 HEIF 格式的照片。');
    }

    if ((file.size > 6 * megabyte || !supported.includes(file.type))
        && typeof createImageBitmap === 'function' && typeof document !== 'undefined') {
        const canvas = document.createElement('canvas');
        if (typeof canvas.toBlob === 'function') {
            let bitmap;
            try {
                bitmap = await createImageBitmap(file);
                const scale = Math.min(1, 2048 / Math.max(bitmap.width, bitmap.height));
                canvas.width = Math.max(1, Math.round(bitmap.width * scale));
                canvas.height = Math.max(1, Math.round(bitmap.height * scale));
                canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
                let blob = await jpeg(canvas, 0.86);
                if (blob?.size > 7.5 * megabyte) blob = await jpeg(canvas, 0.72);
                if (!blob?.size || blob.type !== 'image/jpeg') throw new Error();
                const baseName = file.name.replace(/\.[^.]+$/, '') || '巡检照片';
                file = new File([blob], baseName + '.jpg', { type: 'image/jpeg' });
            } catch {
                throw new Error('无法处理照片，请重拍或选择不超过 8 MB 的 JPEG、PNG 或 WebP 照片。');
            } finally {
                bitmap?.close?.();
            }
        }
    }

    if (!supported.includes(file.type)) throw new Error('当前设备无法转换此格式，请选择 JPEG、PNG 或 WebP 照片。');
    if (!file.size) throw new Error('照片内容为空，请重新拍照。');
    if (file.size > 8 * megabyte) throw new Error('照片超过 8 MB，请降低拍摄分辨率后重试。');
    return file;
}
