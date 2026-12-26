"""从受信环境渲染独立的 OpenClaw 个人工作区。所有输出均为固定文案。"""

import argparse
import json
import math
import os
import re
import secrets
import sys
import tempfile
from pathlib import Path
from string import Template
from urllib.parse import urlsplit

SOURCE = Path(__file__).resolve().parents[1]
REPO = next((path for path in SOURCE.parents if (path / ".git").exists()), SOURCE.parent)


class ConfigError(Exception):
    """仅传入固定文案和已知字段名，禁止包含输入值。"""


def outside_repo(path):
    path = path.expanduser().resolve()
    if path.is_relative_to(REPO):
        raise ConfigError("凭据、运行配置与状态库必须位于仓库外")
    return path


def read_env(path):
    values = {}
    if path:
        for line in outside_repo(path).read_text(encoding="utf-8-sig").splitlines():
            line = line.strip()
            if not line or line.startswith("#"):
                continue
            name, sep, value = line.removeprefix("export ").partition("=")
            name, value = name.strip(), value.strip()
            if not sep or not re.fullmatch(r"[A-Z_][A-Z_0-9]*", name):
                raise ConfigError("环境文件格式错误，请使用每行一个变量的形式")
            if value.startswith(("'", '"')):
                if len(value) < 2 or value[-1] != value[0]:
                    raise ConfigError("环境文件中的引号未闭合")
                value = value[1:-1]
            values[name] = value
    # 不执行文件中的命令，不展开变量。运行环境显式设置的值优先。
    values.update(os.environ)
    return values


def check_url(value, *, local_only=False):
    url = urlsplit(value)
    loopback = url.hostname in {"localhost", "127.0.0.1", "::1"}
    if (not url.hostname or url.username is not None or url.query or url.fragment
            or any(ch.isspace() for ch in value) or "\\" in value or url.port == 0
            or (url.scheme != "https" and not (url.scheme == "http" and loopback))):
        raise ConfigError("请使用无凭据的安全服务地址，仅本机回环允许明文连接")
    if local_only and not loopback:
        raise ConfigError("外网开发模式只能接入本机模拟业务服务")


def render(values, output):
    config = json.loads((SOURCE / "openclaw.example.json").read_text(encoding="utf-8"))
    profile = values.get("PERSONAL_AGENT_MODEL_PROFILE", "intranet")
    providers = config["models"]["providers"]
    if profile not in providers:
        raise ConfigError("请选择内网或开发模型配置")
    config["models"]["providers"] = {profile: providers[profile]}
    model = profile + "/" + providers[profile]["models"][0]["id"]
    defaults = config["agents"]["defaults"]
    defaults["model"]["primary"] = model
    defaults["modelPolicy"]["allow"] = [model]

    values["OPENCLAW_WORKSPACES_DIR"] = str(output.parent / "workspaces")
    values["OPENCLAW_GATEWAY_TOKEN"] = values.get("OPENCLAW_GATEWAY_TOKEN") or secrets.token_hex(32)
    values["BOM_FINAL_ORIGIN"] = values.get("BOM_FINAL_ORIGIN") or values.get("BOM_FINAL_BASE_URL", "")
    values.setdefault("DINGTALK_DIRECT_CONNECT", "true")
    values.setdefault("PERSONAL_AGENT_HTTP_TIMEOUT", "20")
    database = values.get("PERSONAL_AGENT_DB_PATH") or "~/.local/share/openmes-personal-agent/state.sqlite3"
    values["PERSONAL_AGENT_DB_PATH"] = str(outside_repo(Path(database)))
    required = Template(json.dumps(config)).get_identifiers()
    missing = sorted(k for k in required if not values.get(k, "").strip())
    if missing:
        raise ConfigError("缺少必填环境变量 " + "、".join(missing))
    if any("$" + "{" in values[k] or "\x00" in values[k] or "\n" in values[k] for k in required):
        raise ConfigError("环境变量不能包含未解析的占位符或控制字符")
    if values["DINGTALK_OWNER_USER_ID"].strip() == "*" or "," in values["DINGTALK_OWNER_USER_ID"]:
        raise ConfigError("仅允许设置一个明确的本人标识")
    if values["DINGTALK_DIRECT_CONNECT"].lower() not in {"true", "false", "1", "0", "yes", "no", "on", "off"}:
        raise ConfigError("钉钉直连开关无效")
    timeout = float(values["PERSONAL_AGENT_HTTP_TIMEOUT"])
    if not math.isfinite(timeout) or timeout <= 0:
        raise ConfigError("超时时间必须是有限正数")
    check_url(values[profile.upper() + "_MODEL_BASE_URL"])
    for name in ("OPENMES_BASE_URL", "BOM_FINAL_BASE_URL", "BOM_FINAL_ORIGIN"):
        check_url(values[name], local_only=profile == "development")

    def replace(value):
        if isinstance(value, dict):
            return {key: replace(item) for key, item in value.items()}
        if isinstance(value, list):
            return [replace(item) for item in value]
        return Template(value).substitute(values) if isinstance(value, str) else value

    return replace(config)


def private_write(path, content, overwrite):
    path.parent.mkdir(parents=True, mode=0o700, exist_ok=True)
    with tempfile.NamedTemporaryFile(dir=path.parent, mode="w", encoding="utf-8", delete=False) as tmp:
        try:
            os.fchmod(tmp.fileno(), 0o600)
            tmp.write(content)
            tmp.flush()
            os.fsync(tmp.fileno())
            if overwrite:
                os.replace(tmp.name, path)
            else:
                os.link(tmp.name, path)
        finally:
            Path(tmp.name).unlink(missing_ok=True)


def bootstrap(args):
    output = args.output.expanduser().absolute()
    if output.is_symlink():
        raise ConfigError("配置目标不能是符号链接")
    output = outside_repo(output)
    env = read_env(args.env_file)
    config = render(env, output)
    soul = (SOURCE / "SOUL.md").read_text(encoding="utf-8")
    files = {}
    for role, entry in config["agents"]["entries"].items():
        workspace = Path(entry["workspace"])
        if workspace.is_symlink() or workspace.parent.is_symlink():
            raise ConfigError("角色工作区不能是符号链接")
        files[workspace / "SOUL.md"] = soul
        if role != "main":
            files[workspace / "AGENTS.md"] = (SOURCE / "agents" / f"{role}.md").read_text(encoding="utf-8")
    if output in files or output == output.parent / "workspaces":
        raise ConfigError("配置目标与工作区冲突")
    files[output] = json.dumps(config, ensure_ascii=False, indent=2) + "\n"
    for path in files:
        if (path.is_symlink() or path.is_dir() or path == Path(env["PERSONAL_AGENT_DB_PATH"])
                or (args.env_file and path == outside_repo(args.env_file))):
            raise ConfigError("目标文件不安全或与输入文件冲突")
    if args.dry_run:
        print("预检通过，4 个角色、3 个工具服务、仅限本人私聊，未写入文件")
        return
    if not args.overwrite and any(path.exists() for path in files):
        raise ConfigError("已有配置或角色文件，请备份并核对后再指定 --overwrite")
    # 角色全部就绪后，最后原子发布配置。
    for path, content in files.items():
        private_write(path, content, args.overwrite)
    print("已生成权限为 0600 的配置和 4 个角色工作区，请在启动前校验配置")


class Parser(argparse.ArgumentParser):
    def error(self, message):
        self.exit(2, "参数无效，请使用 --help 查看用法\n")


def main():
    parser = Parser(description="初始化个人助理的 OpenClaw 配置")
    parser.add_argument("--env-file", type=Path, help="仓库外的环境文件")
    parser.add_argument("--output", type=Path, default=Path("~/.openclaw/openclaw.json"), help="配置目标")
    parser.add_argument("--dry-run", action="store_true", help="仅验证并输出脱敏摘要")
    parser.add_argument("--overwrite", action="store_true", help="允许替换已有配置和角色文件")
    try:
        bootstrap(parser.parse_args())
    except ConfigError as exc:
        print(exc, file=sys.stderr)
        return 2
    except (OSError, ValueError, KeyError, RuntimeError):
        print("初始化失败，请检查变量格式、配置模板与目录权限", file=sys.stderr)
        return 2
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
