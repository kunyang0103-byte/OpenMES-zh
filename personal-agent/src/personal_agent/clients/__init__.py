"""HTTP 公共边界。上游正文、登录信息和带凭据的 URL 不进入错误消息。"""

import json
from http.client import HTTPException
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener


class ClientError(RuntimeError):
    def __init__(self, message, status=None):
        self.status = status
        super().__init__(message)


class _NoRedirect(HTTPRedirectHandler):
    # 不向重定向地址转发认证头、Cookie 或业务数据。
    def redirect_request(self, *args):
        return None


def http_opener(*handlers, direct=True):
    if direct:
        handlers = (*handlers, ProxyHandler({}))
    return build_opener(_NoRedirect(), *handlers)


def json_bytes(value):
    return json.dumps(value, ensure_ascii=False, allow_nan=False, separators=(",", ":")).encode()


def request(opener, base, path, *, timeout, method="GET", headers=None, query=None,
            body=None, binary=None):
    parsed = urlsplit(base)
    if (parsed.scheme not in ("http", "https") or not parsed.hostname
            or parsed.username is not None or parsed.query or parsed.fragment):
        raise ClientError("服务地址未配置或格式无效")
    url = base.rstrip("/") + path
    if query:
        params = {k: v for k, v in query.items() if v is not None}
        if params:
            url += "?" + urlencode(params, doseq=True)
    headers = {"Accept": binary or "application/json", **(headers or {})}
    if body is not None and not isinstance(body, bytes):
        headers["Content-Type"] = "application/json"
        body = json_bytes(body)
    try:
        req = Request(url, data=body, headers=headers, method=method)
        with opener.open(req, timeout=timeout) as response:
            raw = response.read(64 * 1024 * 1024 + 1)
            if len(raw) > 64 * 1024 * 1024:
                raise ClientError("响应超过大小限制")
            if binary:
                if not raw or response.headers.get_content_type() in ("text/html", "application/json"):
                    raise ClientError("下载未返回有效文件")
                return raw
            if response.status == 204:
                return {}
            return json.loads(raw)
    except HTTPError as exc:
        exc.close()
        hint = {401: "登录已失效", 403: "没有操作权限", 404: "记录或接口不存在",
                409: "数据已变化，请重新预览", 422: "请核对业务参数", 429: "请求过于频繁"}
        raise ClientError(f"服务请求失败（HTTP {exc.code}），{hint.get(exc.code, '请检查上游服务')}",
                          exc.code) from None
    except (OSError, HTTPException):
        raise ClientError("网络连接异常或超时，请核对操作结果") from None
    except (ValueError, RecursionError):
        raise ClientError("请求或服务响应格式无效") from None
