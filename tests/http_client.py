"""Cookie-aware HTTP test client using Python standard library."""

from dataclasses import dataclass
import http.cookiejar
import json
import urllib.error
import urllib.parse
import urllib.request
from typing import Any, Dict, Optional


@dataclass
class HttpResponse:
    status: int
    url: str
    headers: Dict[str, str]
    body: bytes

    @property
    def text(self) -> str:
        return self.body.decode("utf-8", errors="replace")

    def json(self) -> Any:
        return json.loads(self.text)

    @property
    def location(self) -> str:
        for k, v in self.headers.items():
            if k.lower() == "location":
                return v
        return ""


class _NoRedirectHandler(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class SessionClient:
    """HTTP client maintaining isolated session cookies across calls."""

    def __init__(self, base_url: str, timeout: int = 25):
        self.base_url = base_url.rstrip("/")
        self.timeout = timeout
        self.cookie_jar = http.cookiejar.CookieJar()
        self._opener_follow = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.cookie_jar)
        )
        self._opener_nofollow = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.cookie_jar),
            _NoRedirectHandler(),
        )

    def _full_url(self, path: str) -> str:
        if path.startswith("http://") or path.startswith("https://"):
            return path
        return f"{self.base_url}/{path.lstrip('/')}"

    def request(
        self,
        method: str,
        path: str,
        data: Optional[bytes] = None,
        headers: Optional[Dict[str, str]] = None,
        allow_redirects: bool = True,
        timeout: Optional[int] = None,
    ) -> HttpResponse:
        url = self._full_url(path)
        req = urllib.request.Request(url, data=data, headers=headers or {}, method=method.upper())
        opener = self._opener_follow if allow_redirects else self._opener_nofollow
        try:
            with opener.open(req, timeout=timeout or self.timeout) as resp:
                return HttpResponse(
                    status=int(resp.status),
                    url=resp.geturl(),
                    headers=dict(resp.headers.items()),
                    body=resp.read(),
                )
        except urllib.error.HTTPError as exc:
            body = exc.read() if exc.fp else b""
            return HttpResponse(
                status=int(exc.code),
                url=exc.geturl() or url,
                headers=dict(exc.headers.items()) if exc.headers else {},
                body=body,
            )

    def get(self, path: str, allow_redirects: bool = True, timeout: Optional[int] = None) -> HttpResponse:
        return self.request("GET", path, allow_redirects=allow_redirects, timeout=timeout)

    def post_form(
        self,
        path: str,
        fields: Dict[str, Any],
        allow_redirects: bool = True,
        timeout: Optional[int] = None,
    ) -> HttpResponse:
        pairs = []
        for k, v in fields.items():
            if isinstance(v, (list, tuple)):
                for item in v:
                    pairs.append((k, str(item)))
            else:
                pairs.append((k, str(v)))
        encoded = urllib.parse.urlencode(pairs).encode("utf-8")
        return self.request(
            "POST",
            path,
            data=encoded,
            headers={"Content-Type": "application/x-www-form-urlencoded"},
            allow_redirects=allow_redirects,
            timeout=timeout,
        )

    def post_json(
        self,
        path: str,
        payload: Dict[str, Any],
        allow_redirects: bool = True,
        timeout: Optional[int] = None,
    ) -> HttpResponse:
        raw = json.dumps(payload).encode("utf-8")
        return self.request(
            "POST",
            path,
            data=raw,
            headers={"Content-Type": "application/json"},
            allow_redirects=allow_redirects,
            timeout=timeout,
        )

    def login(self, email: str, password: str) -> HttpResponse:
        return self.post_form("login.php", {"email": email, "password": password}, allow_redirects=True)
