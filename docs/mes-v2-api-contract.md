# OpenMES v2 SPA and JSON BFF contract

This contract defines the React 19 SPA and its Laravel browser-facing API. The repository baseline is `dbee7d91`. The endpoint tables are normative for v2. The source links identify the current implementation to reuse, including legacy controllers that render Inertia pages or redirect. The BFF, formal vouchers, bad-part cases, structured station inspection, mid-route SN action, mobile photo grants and staffing imports require implementation. Existing `/api/v1/*` integrations keep their own wire formats.

## URL ownership and navigation

`/mes` and `/mes/*` serve the SPA. `Caddyfile:20` opens the shared routing block and the `/app/*` handler at line 25 proxies Reverb WebSockets. `/api/mes/v1/*` belongs to the same-origin Laravel BFF and must resolve before the SPA fallback. `/station-terminal/*` belongs to the existing fixed-terminal transport and the extensions defined below. [Caddy routing](../Caddyfile#L20) · [Web routes](../backend/routes/web.php) · [Integration API routes](../backend/routes/api.php)

| # | Core page | URL and scope |
| --- | --- | --- |
| 1 | Products and routes | `/mes/engineering/products` · products, revisions, templates, route steps and BOM |
| 2 | Engineering resources | `/mes/engineering/resources` · lines, workstations, capabilities and action libraries |
| 3 | Work orders | `/mes/planning` · order list, release and unlaunched-quantity changes |
| 4 | Receiving | `/mes/warehouse/receiving` · delivery intake and opening stock |
| 5 | Material vouchers | `/mes/warehouse/issues` · requests, ERP preparation lists, issue, receipt, returns and substitutes |
| 6 | Inventory | `/mes/warehouse/inventory` · raw materials, semi-finished stock, finished goods, warehouses, bins and ERP reconciliation |
| 7 | Traveler | `/mes/orders/{id}/traveler` · order and per-unit route execution context |
| 8 | Semi-finished stock and preassembly | `/mes/preassembly` · SN putaway and installation ledger, preassembly batches, parts and allocations |
| 9 | IQC | `/mes/quality/iqc` · inbound inspections, plans and sampling |
| 10 | Quality | `/mes/quality/cases` · approvals, containment, bad parts, rework, scrap and FQC |
| 11 | Shipping | `/mes/shipping` · dispatch and loading/confirmation |
| 12 | Trace | `/mes/trace` · explicit `internal` and `after-sales` views |
| 13 | Fixed terminal | `/mes/terminal` · fullscreen badge-authenticated station work |
| 14 | Wallboard | `/mes/wallboard` · fullscreen shift and line display with staffing |

Account entry is `/mes/login`, with 2FA and forced password change as states of that page. Administration is `/mes/settings`. A delegated photo upload opens `/mes/mobile-upload#token=<token>` on the mobile browser. These are auxiliary screens outside the core page count.

### Five Zero-Jump Laws

1. Mount one persistent `MesShell` for application pages. `/mes/terminal`, `/mes/ipqc` and `/mes/wallboard` are fullscreen application routes. Login and the mobile capture link are standalone entry flows.
2. Group headers only toggle their child links. Toggling a group preserves the selected page, its URL, and its state.
3. Resolve the requested area and trace view explicitly. An inaccessible area shows a 403 in place and an unknown target shows a 404 in place. Internal trace and After-Sales have independent lookups and permissions. A miss in either view stays there.
4. Switching units in the traveler changes the unit while preserving `tab`, order, and applicable filters. A tab with no data shows an empty state for the new unit. Browser history restores the selected unit and tab.
5. Show writes in the current page, tab, or terminal step. Keep the form or scanner usable, show pending, success and field errors there, refresh only the affected data, and preserve the user's draft on conflict. Completion can present an explicit next action for the operator to choose.

## HTTP, authorization and schema conventions

- Use `Accept: application/json` for JSON and same-origin cookies (`credentials: 'same-origin'`). Run the BFF through Laravel's `web` session and CSRF middleware with Sanctum stateful web authentication for protected routes. Use `GET /csrf-token` followed by `X-CSRF-TOKEN` on unsafe methods including login, PIN, 2FA and logout. A same-origin client may instead use the decoded `XSRF-TOKEN` cookie in `X-XSRF-TOKEN`. Refresh CSRF after a session rotation. Machine, ERP and legacy token clients use their existing transport.
- Return `{ "ok": true, "data": ..., "message"?: string, "meta"?: {...} }`. Each table describes `data`, with HTTP 200 unless a different status is shown. Empty success is `data: null`. Lists explicitly marked `Page<T>` return `data: T[]` with `meta: {page,per_page,total,last_page}`. Default `page=1`, `per_page=25`, maximum 100. Each `List` query supports these two keys plus optional `q` (maximum 120 characters). Use a stable sort with `id` as tie-breaker. A plain array response has no pagination.
- All `/api/mes/v1/*` outcomes use the declared HTTP status and media type. Middleware, framework exceptions and legacy adapters must produce JSON for errors regardless of `Accept`, including for binary download requests. HTTP 302 and `Location`-based navigation are forbidden. `GET /csrf-token`, auth, terminal, mutable work views and all evidence responses use `Cache-Control: private, no-store`.
- Actor, tenant, terminal binding, permissions, route version and audit metadata come from the server. Recheck policy and tenant membership on every mutation and follow every nested ID back to its parent. The BFF gives 404 for missing or cross-tenant records and 403 for policy denial in visible scope. Menu visibility and `allowed_actions` are UI hints. Mutations also check line access, station/route craft qualification, inventory/quality state and separation of duties where applicable.
- Commands marked `Key` require an `Idempotency-Key` header containing a UUID. Persist a receipt scoped to tenant, actor, method, path and key, with a digest of normalized fields and file SHA-256 when applicable. Replay the committed result for the same command. A different input with the same key yields 409 `IDEMPOTENCY_MISMATCH`. Route draft save, work-order plan adjustments, terminal operations and preassembly have the request identities in their own rows. Domain checks and ledger changes run in a transaction with appropriate row locks. Use the same key to recover an uncertain result and a fresh key after correcting input. Treat ERP queue acceptance separately from ERP acknowledgment.
- Shape notation is structural. `field?` is optional, `T|null` is nullable and `A[]` is an array. Quoted alternatives are literal values. `Patch<T>` accepts a nonempty subset of writable fields. `Id` is a positive safe JSON integer, `Count` a nonnegative safe integer, `Qty` is a nonnegative decimal **string** with up to three fractional digits, and `Qty+` is positive. For material vouchers, component bindings and bad-part quantities, allow up to four fractional digits and a minimum positive quantity of `0.0001`. `Date` is `YYYY-MM-DD` in the plant calendar and `Time` is RFC 3339 with offset. `S(n)` is a nonempty string of at most `n` characters, `KeyId` matches `^[a-z][a-z0-9_]{0,39}$`, `ULID` is a 26-character Crockford ULID, `Sha256` is 64 lowercase hex characters, `UUID` is a UUID string and `Token` is an opaque string. `URL` is a same-origin path, except a mobile share URL can be absolute on the same origin. `—` means no query or body. Write bodies accept only declared fields. Read fields without `?` are always present. Collections use empty arrays for no results. Lists with enums check the literal values from the corresponding response schema. The named media types in download rows describe the raw success response body.

| Status | Exact error body and meaning |
| --- | --- |
| 401 | `{ok:false,code:"UNAUTHENTICATED",message:string}` · absent, incomplete, expired or invalid session/grant. Invalid password/PIN uses this generic error. |
| 403 | `{ok:false,code:"FORBIDDEN",required_permissions:string[],message?:string}` · missing grants or failed scope/qualification. An empty array is valid for actor or resource eligibility failures. |
| 404 | `{ok:false,code:"NOT_FOUND",message:string}` · unknown endpoint, resource or requested trace target. |
| 409 | `{ok:false,code:string,message:string,details?:{current_token?:Token,current_version?:Count,current_revision?:Count,current_status?:string,resource_id?:Id,blocking_codes?:string[]}}` · stale route, approval, station focus, preview or signature, invalid state transition or conflicting receipt. Stable codes include `STALE_DRAFT`, `STALE_FINGERPRINT`, `STALE_PREVIEW`, `STALE_STATION`, `STALE_SIGNATURE`, `STATE_CONFLICT` and `IDEMPOTENCY_MISMATCH`. |
| 419 | `{ok:false,code:"CSRF_MISMATCH",message:string}` · refresh the token and check the current actor before retrying. |
| 422 | `{ok:false,message:string,errors:Record<string,string[]>}` · key paths use dot notation such as `rows.0.received_qty`. Use `_` for a form-level error. |
| 429 | `{ok:false,code:"RATE_LIMITED",message:string,retry_after:Count}` · seconds until retry, also sent as `Retry-After`. |
| 500 | `{ok:false,code:"SERVER_ERROR",message:string}` · redact stack traces, infrastructure details and submitted secrets. |

Common shapes used below:

```text
ActorRef = {id:Id,name:string}
CodeRef = {id:Id,code:string,name:string}
Evidence = {id:Id,filename:string,media_type:string,bytes:Count,sha256:Sha256,url:URL,uploaded_at:Time}
AuditRef = {created_at:Time,created_by:ActorRef,updated_at:Time}
JobStatus = {id:Id,kind:string,status:"queued"|"running"|"succeeded"|"failed",
             queued_at:Time,started_at:Time|null,finished_at:Time|null,message:string|null}
Challenge = {challenge:Token,expires_at:Time,methods:("pin"|"password")[]}
Credential = {quality_challenge:Token,quality_method:"pin"|"password",quality_credential:S(512)}
Signature = {id:ULID,role:"self"|"mutual"|"quality",by:ActorRef,signed_at:Time}
```

## 集团 AD 管理

独立页面 `/mes/ad-directory` 仅向管理员开放，登录后可返回该页面。以下接口要求 `auth:web` 和本租户的 `Admin` 角色，工位账号即使持有管理员角色也不能访问。未登录返回 401，无权限返回 403，跨租户或非 AD 目标账号返回 404。未知字段、无效配置、停用自己或给停用的域账号开启登录返回 422。

| 方法 | 相对于 `/api/mes/v1` 的路径 | 请求 | 响应 data |
| --- | --- | --- | --- |
| GET | `/settings/ad-directory` | 无 | `{config,stats,recent_runs,roles,lines}`，最近 10 次同步、可分配角色与本租户产线 `{id,code,name,is_active}` |
| PUT | `/settings/ad-directory/config` | 配置变更字段 | `{config,stats}` |
| POST | `/settings/ad-directory/test-connection` | 可选配置草稿 | `{ok,protocol,ou_count,sample_active_employees,message,tested_at}`，仅无草稿时更新已保存配置的自检结果 |
| POST | `/settings/ad-directory/ous` | 与连通性自检相同的可选配置草稿 | `{protocol,sync_base_dn,total_active_employees,items}`，只读获取组织架构，不写入自检或同步记录 |
| POST | `/settings/ad-directory/sync` | `{}` | `{run,stats}`，同租户并发执行返回 409 `AD_SYNC_IN_PROGRESS` |
| POST | `/settings/ad-directory/apply-role-rules` | `{include_customized?:boolean}`，默认 `false` | `{applied_count,skipped_customized_count,skipped_admin_count}`，每分钟限 10 次，写入 `ad_role_rules_applied` 审计 |
| GET | `/settings/ad-directory/users` | 可选 `q,status,dept,page,per_page` | `{items,departments}` 和分页 `meta` |
| PATCH | `/settings/ad-directory/users/{user}` | 可选 `ad_login_override`、`ad_login_override_reason`、`workbench_login_enabled`、`role_ids` 或 `roles`、`workbench_permissions`、`line_ids`、`reset_rights_to_rules` | `{user}`，关闭登录时吊销令牌并使浏览器会话失效 |
| GET | `/settings/ad-directory/runs` | 可选 `page,per_page` | 同步任务数组和分页 `meta` |

| 响应结构 | 字段与取值 |
|---|---|
| `AdConfig` | `is_enabled,server,port,use_starttls,tls_server_name,ca_file,base_dn,sync_base_dn,bind_dn,require_employee_id,strip_ou_prefix,auto_sync_enabled,sync_cron,default_role_name,default_workbench_permissions,default_line_assignment,default_line_ids,role_mapping_rules,default_workbench_login_enabled,link_existing_by_employee_no,login_access_policy,allowed_dept_prefixes`，另含只读 `has_bind_password,has_ca_cert_pem,config_source,last_tested_at,last_test_ok,last_test_summary,last_synced_at`。来源为 `database/file/env/unconfigured`，端口为空时使用协议默认值。 |
| `AdRoleMapping` | `{name,dept_prefix?,title_keywords?,role_name,workbench_permissions?,line_ids?}`。名称必填且最多 100 字符，部门前缀最多 512 字符，岗位关键字最多 30 个且各不超过 100 字符。部门与岗位至少配置一项。 |
| `AdOu` | `items` 的每个元素含部门路径 `path`、组织单元 `dn`、直属在职人数 `direct_active_count` 和包含全部下级的在职人数 `subtree_active_count`，按路径升序排列。协议为 `ldaps` 或 `starttls`。仅统计符合工号要求的在职账号，未归属任何已返回 OU 的员工仍计入总数。 |
| `AdStats` | 整数 `total_ad_users,active_ad_users,disabled_ad_users,workbench_enabled_users,department_count`。 |
| `AdUser` | `id,name,username,employee_no,ad_account,email,ad_title,ad_company,ad_manager_name,ad_dept_path,ad_disabled,last_ad_sync_at,auth_source,workbench_login_enabled,ad_login_override,ad_login_override_reason,dept_whitelisted,login_policy_source,role_ids,line_ids,workbench_permissions,ad_rights_customized,ad_matched_rule`，`roles` 为角色名数组，`lines` 为 `{id,code,name}` 数组。`workbench_permissions` 是按名称排序的工作台直接权限列表，`ad_rights_customized` 为布尔值，`ad_matched_rule` 为命中规则名称或 `null`。 |
| `AdSyncRun` | `id,tenant_id,tenant_key,actor_id,trigger,status,started_at,finished_at,duration_ms,synced_count,created_count,updated_count,linked_count,disabled_count,reenabled_count,skipped_non_employee_count,conflict_count,summary,error_samples,error_message,created_at,updated_at`。历史记录含可空的 `actor{id,name}`，触发方式为 `manual/schedule/cli`，冲突样本为 `{employee_no,reason}`。 |

- 仅单机平台（`tenant_id=null`）可从环境变量或私有文件读取配置和只读账号密码。其他租户只读取本租户数据库记录，未配置时返回 `config_source=unconfigured`、`is_enabled=false` 和空连接信息。即使连接参数相同，也必须单独提供密码。租户管理员在保存、自检和读取组织架构时须使用 `ca_cert_pem`，提交非空 `ca_file` 返回 422。
- 仅允许 LDAPS 或启用 StartTLS 的 LDAP，必须提供有效 CA。主机名禁止使用 localhost 及其子域，IPv4 地址禁止使用回环、未指定和链路本地网段，允许企业私有网段。服务账号应仅有查询权限。密码 `bind_password` 与证书 `ca_cert_pem` 只写，`clear_ca_cert_pem=true` 清除保存的证书。仅在服务器、有效端口、加密方式、证书主机名、CA 和只读账号均不变时可复用密码。修改上述配置后，测试和启用均需重新填写密码，停用保存时留空将清除原密码。数据库保存的 CA 设置优先，清空后不会恢复环境证书。
- 集团 AD 账号在「系统设置 → 账号安全」使用域密码设置个人 PIN。车间签核使用 PIN 或获授权的工牌，离职停用时清除 PIN、关闭工位会话并禁止刷卡。
- 车间花名册只显示已绑定工牌或具备相应车间权限的在职 AD 员工。停用人员不计入物料签收人数，也不进入返工指派列表。车间单人或批量调整产线、单人调整工牌权限时，实际变更的 AD 账号标记为手动调整，后续同步保留这些分配。
- `login_access_policy` 默认为 `all`，按 `default_workbench_login_enabled` 决定默认权限。`dept_whitelist` 模式只允许命中 `allowed_dept_prefixes` 的部门，空列表默认拒绝。最多 200 条路径，每条不超过 512 字符，去除首尾空白与斜杠后按顺序去重。使用省略组织前缀后的路径，区分大小写，匹配完整路径或以 `/` 分隔的下级路径。策略单独变更无需重填只读账号密码，保存时立即重算，后续同步按调岗后的部门重算。
- `role_mapping_rules` 为最多 100 条 `AdRoleMapping` 组成的有序数组，首条命中生效。部门匹配完整路径段，岗位按不区分大小写的子串匹配任一关键字。两种条件同时填写时必须同时满足。目标系统角色须为已存在的 `web` 角色，禁止管理员和售后。工作台权限仅接受 `WorkbenchPermissions::ALL`，保留范围外的自定义直接权限。未命中时采用 `default_role_name` 和 `default_workbench_permissions`。单独修改映射策略无需重填服务账号密码。
- 规则 `line_ids` 非空时使用指定产线，留空沿用 `default_line_assignment`。`none` 不分配，`all_lines` 分配本租户全部启用产线，`selected_lines` 使用 `default_line_ids`。只接受本租户已启用且未删除的产线。已指定产线若随后停用，将在重算时剔除。
- 保存变更时立即重算本租户在职且未手动调整的 AD 人员。目录同步按最新部门和岗位重算，自动分配始终跳过管理员。批量重算默认保留手动调整，显式传 `include_customized=true` 时在职非管理员将恢复自动分配。此操作与个人登录例外相互独立。
- 单人编辑角色、直接权限或产线会标记手动调整，后续同步保留。单独修改登录策略不会触发手动调整。传 `reset_rights_to_rules=true` 立即恢复非管理员账号的自动分配，与 `role_ids`、`roles`、`workbench_permissions`、`line_ids` 互斥。
- `ad_login_override` 接受 `allow` 或 `deny`，可附带最多 255 字符的 `ad_login_override_reason`。显式传 `null` 恢复继承并清空原因。同步保留个人例外，离职停用始终优先。若同时提交个人例外和登录开关，以个人例外为准。单独切换开关时，与部门策略一致则恢复继承，不一致则记录个人例外。策略保存和手动同步均保护当前操作人，个人设置不能关闭自己的登录。
- `dept_whitelisted` 是白名单模式下的部门命中结果，与个人例外和离职状态无关。`login_policy_source` 的值为 `ad_disabled/override_allow/override_deny/whitelist/outside_whitelist/all`。调岗导致关闭登录时吊销会话及令牌，保留个人 PIN 与工位会话。
- 组织架构读取、自检和手动同步各限每分钟 10 次。自动同步按已启用租户的五段 Cron 和工厂时区执行。同步状态为 `running/succeeded/partial/failed`，记录新增、更新、关联、停用、复职、跳过与冲突计数及至多 50 条掩码冲突样本。仅明确禁用的账号触发离职停用，目录缺失不会批量停用员工。
- 人员状态支持 `all/active/ad_disabled/login_enabled/login_disabled/whitelisted/outside_whitelist/override`。白名单命中和未命中筛选仅在白名单模式下返回人员，`override` 筛选所有存在个人例外的账号。分页每页默认 25 条，可选 1–100 条。售后角色必须单独使用。默认角色禁止管理员和售后。

## Auth and session

| Method | Path relative to `/api/mes/v1` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/me` | — | `Session` |
| GET | `/csrf-token` | — | `{csrf_token:Token,pin_enabled:boolean,ad_enabled:boolean}` |
| POST | `/auth/login` | `{username:S(255),password:S(512),remember?:boolean}` | `AuthResult` |
| POST | `/auth/pin` | `{username:S(255),pin:string}` · exactly six digits | `AuthResult` |
| POST | `/auth/2fa` | `{code:string}` (six digits) or `{recovery_code:S(255)}` · exactly one | `AuthResult` |
| POST | `/auth/logout` | `{}` | `null` |
| POST | `/auth/change-password` | `{current_password:S(512),new_password:S(512),new_password_confirmation:S(512)}` · minimum eight for the new password | `Session` |

```text
Session = {user:{id:Id,username:string,name:string,badge_assigned:boolean,realtime_enabled:boolean,
                 auth_source:"local"|"ad",employee_no:string|null},
           auth_source:"local"|"ad",employee_no:string|null,
           tenant_id:Id|null,roles:string[],permissions:string[],default_path:URL|null,
           force_password_change:boolean,badge_assigned:boolean,realtime_enabled:boolean}
AuthResult = {state:"two_factor_required",session:null} |
             {state:"authenticated"|"password_change_required",session:Session}
```

登录页按 `GET /csrf-token` 的 `ad_enabled` 展示工号提示。`POST /auth/login` 的 `username` 优先匹配精确用户名，然后唯一工号，含 @ 时可匹配邮箱。登录成功与 `GET /me` 的会话及用户均返回 `auth_source` 和 `employee_no`。域账号只校验域密码，禁止在 MES 内改密（422）。目录未配置、私有文件权限异常或连接异常返回脱敏 503，错误码为 `AD_UNCONFIGURED`、`AD_FILE_PERMISSIONS` 或 `AD_UNAVAILABLE`。

本地账号和 AD 账号只要已启用双重验证或存在确认时间，密码和 PIN 登录都须完成二次验证。此时 `POST /api/auth/login` 返回 422，不签发令牌。Web 和 MES 登录完成后清除待验证的挑战信息。

Keep pending 2FA in the regenerated server session. `/me` returns 401 while 2FA is pending. On successful password/PIN/2FA login regenerate the authenticated session and update last login. Consume a recovery code once. Resolve `default_path` to an authorized `/mes` route using the existing role precedence. A valid forced-change session can read `/me` and CSRF and can change password or log out. Other BFF calls return 403 until the password changes. Invalidate the web session on logout. Reuse configured password rules and PIN feature flag and enforce legacy rate ceilings of 10 password attempts and 5 PIN or 2FA attempts per minute. [Web auth](../backend/app/Http/Controllers/Web/AuthController.php) · [2FA challenge](../backend/app/Http/Controllers/Web/TwoFactorChallengeController.php)

## Engineering

`execution.engineer` and the master-data resource policies govern writes. Route readers may have `execution.engineer` or `execution.quality`. Approval requires `execution.quality` and publish requires `execution.engineer`. Product revisions and their lifecycle are distinct from route versions. Master-data lists include inactive rows unless filtered. References for new work must be active and in tenant scope. [Route controller](../backend/app/Http/Controllers/Web/Operator/RouteDesignController.php) · [Execution grants](../backend/app/Services/Execution/Execution.php) · [Product revision model](../backend/app/Models/ProductRevision.php)

| Method | Path relative to `/api/mes/v1/engineering` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/products` | `List & {is_active?:boolean,product_kind?:ProductKind}` | `Page<Product>` |
| POST | `/products` | `ProductInput` | `Product` · 201 |
| POST | `/products/quick-start` | `QuickStartInput` | `{product:Product,template:Template,revision:Revision,route_revision_id:Id}` · 201 |
| GET | `/products/{id}` | — | `Product & {revisions:Revision[]}` |
| GET | `/products/{id}/subassembly-tree` | `{revision_id?:Id}` | `SubassemblyTree` (`{root,selected_revision,available_revisions,summary,children,used_in_parents}`) |
| PUT, PATCH | `/products/{id}` | `Patch<ProductInput>` | `Product` |
| GET | `/products/{id}/revisions` | `List & {lifecycle_status?:RevisionState}` | `Page<Revision>` |
| POST | `/products/{id}/revisions` | `RevisionInput` | `Revision` · 201 |
| GET | `/revisions/{id}` | — | `Revision` |
| PATCH | `/revisions/{id}` | `Patch<RevisionInput>` | `Revision` |
| POST | `/revisions/{id}/release` | `{}` | `Revision` |
| POST | `/revisions/{id}/obsolete` | `{}` | `Revision` |
| GET | `/products/{id}/templates` | `List & {is_active?:boolean}` | `Page<Template>` |
| POST | `/products/{id}/templates` | `TemplateInput` | `Template` · 201 |
| GET | `/templates/{id}` | — | `Template` |
| PATCH | `/templates/{id}` | `Patch<TemplateInput>` | `Template` |
| GET | `/materials` | `List & {is_active?:boolean,tracking_type?:TrackingType,material_type_id?:Count,default_intake_mode?:"default"|"ordinary"|"quality"}` (`0` = uncategorized) | `Page<Material>` |
| POST | `/materials` | `MaterialInput` | `Material` · 201 |
| GET | `/materials/reference` | — | `{process_templates:ProducingTemplate[]}` |
| GET | `/materials/{material}` | — | `Material` |
| PUT, PATCH | `/materials/{material}` | `Patch<MaterialInput> & {tracking_reason?:S(500)|null,confirm_impact?:boolean}` | `Material` |
| GET | `/materials/{material}/tracking-impact` | `{to:TrackingType}` | `TrackingImpact` |
| POST | `/materials/batch-tracking-impact` | `TrackingSelection` | `BatchTrackingImpact` |
| GET | `/materials/{material}/tracking-changes` | `{page?:Id,per_page?:Id}` | `Page<TrackingChange>` |
| POST | `/materials/batch-tracking` | `TrackingSelection & {reason?:S(500)|null,confirm_impact?:boolean}` | `{updated_count:Count,tracking_type:TrackingType,items:Material[]}` |
| POST | `/materials/{material}/toggle-active` | — | `Material` |
| DELETE | `/materials/{material}` | — | `{id:Id,deleted:true}` |
| GET | `/material-types` | `List` | `Page<MaterialType>` |
| POST | `/material-types` | `MaterialTypeInput` | `MaterialType` · 201 |
| PUT, PATCH | `/material-types/{materialType}` | `Patch<MaterialTypeInput>` | `MaterialType` |
| DELETE | `/material-types/{materialType}` | — | `{id:Id,deleted:true}` |
| GET | `/unit-aliases` | `List` | `Page<UnitAlias>` with `meta.known_units:string[]` |
| POST | `/unit-aliases` | `UnitAliasInput` | `UnitAlias` · 201 |
| PUT, PATCH | `/unit-aliases/{unitAlias}` | `Patch<UnitAliasInput>` | `UnitAlias` |
| DELETE | `/unit-aliases/{unitAlias}` | — | `{id:Id,deleted:true}` |
| GET | `/templates/{id}/bom` | `List & {template_step_id?:Id}` | `Page<BomItem>` |
| POST | `/templates/{id}/bom` | `BomInput` | `BomItem` · 201 |
| PATCH | `/templates/{id}/bom/{item}` | `Patch<BomInput>` | `BomItem` |
| DELETE | `/templates/{id}/bom/{item}` | — | `{id:Id,deleted:true}` |
| GET | `/templates/{id}/bom/snapshots` | — | `{execution_boms:ErpSnapshot[],trial_route_boms:TrialSnapshot[]}` |
| POST | `/templates/{id}/bom/sync-from-snapshot` | `BomSnapshotSyncInput` | `BomSnapshotSyncResult` |
| POST | `/templates/{id}/bom/import-preview` | multipart `{file:File}` · CSV, XLSX or XLS, up to 10 MiB | `{template_id:Id,token:Token\|null,expires_at:Time\|null,rows:BomImportRow[],can_import:boolean}` |
| POST | `/templates/{id}/bom/import` | `Key`, `{token:Token}` | `{created:Count,updated:Count,items:BomItem[]}` |
| GET | `/lines` | `List & {is_active?:boolean}` | `Page<Line>` |
| POST | `/lines` | `LineInput` | `Line` · 201 |
| GET | `/lines/{id}` | — | `Line` |
| PATCH | `/lines/{id}` | `Patch<LineInput>` | `Line` |
| GET | `/warehouses` | — | `WarehouseRef[]` |
| GET | `/workstations` | `List & {line_id?:Id,is_active?:boolean,capability_id?:Id}` | `Page<Station>` |
| POST | `/workstations` | `StationInput & {line_id:Id}` | `Station` · 201 |
| GET | `/workstations/{id}` | — | `Station` |
| PATCH | `/workstations/{id}` | `Patch<StationInput>` | `Station` |
| GET | `/capabilities` | `List & {is_active?:boolean}` | `Page<Capability>` |
| POST | `/capabilities` | `CapabilityInput` | `Capability` · 201 |
| PATCH | `/capabilities/{id}` | `Patch<CapabilityInput>` | `Capability` |
| GET | `/standard-actions` | `List & {kind?:ActionKind,segment_id?:Id}` | `Page<ActionVersion>` |
| POST | `/standard-actions` | `ActionInput` | `ActionVersion` · 201 |
| POST | `/standard-actions/{segment}/versions` | `ActionInput` | `ActionVersion` · 201 |
| GET | `/operation-templates` | `List` | `Page<OperationTemplate>` |
| POST | `/revisions/{id}/operation-templates` | `{name:S(120),step:RouteStep}` | `OperationTemplate` · 201 |
| DELETE | `/operation-templates/{id}` | — | `{id:Id,deleted:true}` |
| GET | `/revisions/{id}/route` | `{version?:Count}` · default 0 for current draft | `RouteView` |
| GET | `/revisions/{id}/route/options` | — | `RouteOptions` |
| GET | `/routes/{revision}` | `{version?:Count}` | `RouteView & RouteOptions` with workspace references |
| GET | `/routes/{revision}/options` | — | `RouteOptions` |
| POST | `/revisions/{id}/route/draft` | `{version?:Id}` · source published version, defaults to latest, then template seed | `Draft` · 201 |
| PUT | `/revisions/{id}/route/draft` | `{token:ULID,request_id:S(64),design:RouteDesign,sync_template_bom?:boolean}` | `{draft:Draft,save:{request_id:S(64),previous_token:ULID,token:ULID},template_bom_sync?:TemplateBomSyncSummary}` |
| GET | `/revisions/{id}/route/draft/receipts/{request_id}` | — | `SaveReceipt` |
| DELETE | `/revisions/{id}/route/draft` | `{token:ULID}` | `{revision_id:Id,draft:null}` |
| POST | `/revisions/{id}/route/validate` | `{design:RouteDesign}` | `RouteInspection` |
| GET | `/revisions/{id}/route/inspection` | `{token:ULID}` | `RouteInspection` |
| POST | `/revisions/{id}/route/approve` | `{token:ULID,fingerprint:Sha256}` | `{draft:Draft,inspection:RouteInspection}` |
| POST | `/revisions/{id}/route/publish` | `{token:ULID}` | `{revision_id:Id,version:Id,published_at:Time,fingerprint:Sha256,frozen:FrozenRoute}` · 201 |

```text
ProductKind = "finished"|"semi_finished"
ProductInput = {code:S(50),name:S(255),description?:string|null,unit_of_measure?:S(20)|null,is_active?:boolean,product_kind?:ProductKind}
QuickStartInput = {code:S(50),name?:S(255)|null,description?:string|null,unit_of_measure?:S(20)|null,product_kind?:ProductKind,
                   revision_code:S(50),template_name?:S(255)|null,blueprint?:S(64)|null,line_id?:Id|null,reuse_existing_product?:boolean}
Product = CodeRef & {description:string|null,unit_of_measure:string|null,is_active:boolean,product_kind:ProductKind,
                     manufactured_material:(CodeRef & {tracking_type:TrackingType,producing_process_template_id:Id|null})|null}
SubassemblyRevisionOption = {id:Id,code:string,lifecycle_status:RevisionState|null,has_published_route:boolean,
                             published_route_version:Id|null,has_draft_route:boolean,
                             route_status:"published"|"draft"|"none",is_default:boolean}
SubassemblyNode = {key:string,product_id:Id|null,code:string,name:string,product_kind:ProductKind,is_active:boolean,
                   unit_of_measure:string,material_id:Id|null,tracking_type:TrackingType|null,supply_mode:SupplyMode,
                   quantity_per_unit:number,cumulative_quantity:number,scrap_percentage:number,per:BomBasis,
                   source_type:"route_bom"|"route_draft_bom"|"preassembly_feeder"|"preassembly_draft_feeder",
                   source_label:string,step_number:Id|null,step_name:string|null,step_labels:string[],
                   step_summary:string|null,notes:string|null,latest_revision_id:Id|null,latest_revision_code:string|null,
                   latest_revision_status:RevisionState|null,route_status:"published"|"draft"|"none",
                   published_route_version:Id|null,depth:Count,cycle_detected:boolean,children:SubassemblyNode[]}
SubassemblyParent = {product_id:Id,code:string,name:string,product_kind:ProductKind,is_active:boolean,
                     quantity_per_unit:number,unit_of_measure:string,source_label:string,source_revision_id:Id,
                     source_revision_code:string,source_route_version:Count,source_route_is_draft:boolean,
                     step_number:Id|null,step_name:string|null,step_labels:string[],step_summary:string|null}
SubassemblyTree = {root:{id:Id,code:string,name:string,product_kind:ProductKind,is_active:boolean,unit_of_measure:string,
                         latest_revision_id:Id|null,latest_revision_code:string|null,latest_revision_status:RevisionState|null,
                         route_status:"published"|"draft"|"none",published_route_version:Id|null,
                         source_revision_id:Id|null,source_revision_code:string|null,
                         source_route_version:Count|null,source_route_is_draft:boolean},
                   selected_revision:SubassemblyRevisionOption|null,available_revisions:SubassemblyRevisionOption[],
                   summary:{direct_count:Count,total_count:Count,unique_count:Count,max_depth:Count,has_cycle:boolean},
                   children:SubassemblyNode[],used_in_parents:SubassemblyParent[]}
RevisionState = "draft"|"released"|"obsolete"
RevisionInput = {revision_code:S(50),process_template_id?:Id|null,description?:S(255)|null,
                 change_reason?:S(255)|null,external_ref?:S(255)|null,effective_from?:Date|null,effective_to?:Date|null}
Revision = {id:Id,product_type_id:Id,revision_code:string,lifecycle_status:RevisionState,
            process_template_id:Id|null,description:string|null,change_reason:string|null,external_ref:string|null,
            effective_from:Date|null,effective_to:Date|null}
TemplateInput = {name:S(255),version?:Id,is_active?:boolean}
Template = {id:Id,product_type_id:Id,name:string,version:Id,is_active:boolean,
            steps:{id:Id,name:string,number:Id,workstation_id:Id|null}[]}
TrackingType = "none"|"batch"|"serial"
TrackingSelection = {material_ids:Id[],tracking_type:TrackingType}
TrackingTotals = {active_lots_count:Count,active_lots_qty:number,available_sublots_count:Count,serial_units_count:Count,
                  open_voucher_lines_count:Count,running_batch_allocations_count:Count,pending_receipts_count:Count,
                  draft_routes_count:Count,published_routes_exceeding_target_count:Count}
TrackingImpact = {material_id:Id,material_code:string,material_name:string,from_type:string,to_type:TrackingType,
                  changed:boolean,has_impact:boolean,counts:TrackingTotals & {serial_units_by_status:Record<string,Count>|[]},
                  items:{key:string,label:string,count:Count,level:"warning"}[]}
BatchTrackingImpact = {to_type:TrackingType,affected_count:Count,has_impact:boolean,totals:TrackingTotals,items:TrackingImpact[]}
TrackingChange = {id:Id,material_id:Id,from_type:string,to_type:TrackingType,from_label:string,to_label:string,
                  source:"manual"|"batch"|"admin"|"api_v1"|"erp_import"|"product_sync",source_label:string,reason:string,
                  impact:TrackingImpact,performed_by:Id|null,performer_name:string|null,performed_at:Time}
IntakeMode = "ordinary"|"quality"
ProducingTemplate = {id:Id,name:string,product_type_id:Id,product_code:string,product_name:string,latest_released_revision:string|null}
MaterialSource = {is_manufactured:boolean,producing_process_template_id:Id|null}
MaterialInput = {code:S(50),name:S(255),description?:string|null,material_type_id?:Id|null,unit_of_measure?:S(20)|null,
                 is_manufactured?:boolean,producing_process_template_id?:Id|null,
                 tracking_type?:TrackingType,default_intake_mode?:IntakeMode|null,default_scrap_percentage?:number,is_active?:boolean}
Material = CodeRef & MaterialSource & {description:string|null,material_type_id:Id|null,unit_of_measure:string,
           tracking_type:TrackingType,default_intake_mode:IntakeMode|null,default_scrap_percentage:number|string,is_active:boolean}
MaterialTypeInput = {code:S(30),name:S(100)}
MaterialType = CodeRef & {read_only:boolean}
UnitAliasInput = {alias:S(20),unit:S(20)}
UnitAlias = UnitAliasInput & {id:Id}
BomQuantity = positive decimal string with up to four fractional digits
BomComponent = {material_id:Id,product_type_id?:null} | {product_type_id:Id,material_id?:null}
BomBasis = "unit"|"carton"|"pallet"
SupplyMode = "factory_bind"|"factory_consumable"|"supplier_provided"
BomInput = BomComponent & {template_step_id?:Id|null,quantity_per_unit:BomQuantity,per?:BomBasis,supply_mode?:SupplyMode|null,
                          scrap_percentage?:number,consumed_at?:"start"|"during"|"end",sort_order?:Count,notes?:string|null}
BomItem = {id:Id,process_template_id:Id,material_id:Id|null,product_type_id:Id|null,template_step_id:Id|null,
           template_step:{id:Id,step_number:Id,name:string}|null,
           snapshot_steps:{step_number:Id,step_name:string,qty:number}[],
           material:(CodeRef & {tracking_type:TrackingType})|null,product_type:CodeRef|null,
           quantity_per_unit:BomQuantity,per:BomBasis,scrap_percentage:number,consumed_at:"start"|"during"|"end",
           supply_mode:SupplyMode|null,effective_supply_mode:SupplyMode,sort_order:Count,notes:string|null}
BomImportRow = {row:Id,action:"create"|"update"|"error",item:BomInput|null,errors:Record<string,string[]>}
ErpSnapshotRow = FrozenBom & {code:string|null,name:string|null,tracking_type:TrackingType|null}
ErpSnapshot = {revision_id:Id,revision_code:string,source:"erp",label:string,read_only:true,
               source_ref:string,snapshot_at:Time,rows:ErpSnapshotRow[]}
TrialSnapshotRow = (RouteBom|FrozenBom) & {code:string|null,name:string|null,step:Id|null,step_name:string|null,tracking_type:TrackingType|null,supply_mode:SupplyMode}
TrialSnapshot = {revision_id:Id,revision_code:string,source:"trial",label:string,version:Count,rows:TrialSnapshotRow[]}
BomSnapshotSyncInput = {source:"erp"|"trial",revision_id:Id,version?:Count|null,mode?:"merge"|"replace"}
TemplateBomSyncSummary = {created:Count,updated:Count,removed:Count,skipped:{missing_material:Count,cycle:Count,zero_qty:Count},
                          steps_created:Count,steps:{id:Id,step_number:Id,name:string,kind:string,workstation_id:Id|null}[],
                          source:"erp"|"trial",revision_id:Id,version:Count|null,source_label:string,synced_ids:Id[]}
BomSnapshotSyncResult = TemplateBomSyncSummary & {items:BomItem[]}
LineInput = {code:S(50),name:S(255),description?:string|null,warehouse_id?:Id|null,is_active?:boolean,planning_efficiency_pct?:number|null}
WarehouseRef = {id:Id,code:string,name:string,kind:"raw_material"|"mixed",is_default?:boolean,is_active:boolean}
Line = {id:Id,code:string,name:string,description:string|null,warehouse_id:Id|null,warehouse:WarehouseRef|null,is_active:boolean,planning_efficiency_pct:number|null}
StationInput = {code:S(50),name:S(255),is_active?:boolean,workstation_type_id?:Id|null,capability_ids?:Id[]}
Station = {id:Id,line_id:Id,code:string,name:string,is_active:boolean,workstation_type_id:Id|null,capability_ids:Id[]}
CapabilityInput = {code:S(50),name:S(255),description?:string|null,is_active?:boolean}
Capability = {id:Id,code:string,name:string,description:string|null,is_active:boolean,scope:"system"|"tenant"}
ActionKind = "order_preparation"|"unit_label_confirm"|"material_bind"|"instruction"|"timed_operation"|
             "device_test"|"record_field"|"check_item"|"pack_to_stock"|"finish_step"|"inspection_sheet"|"bind_final_sn"
ActionInput = {code:S(60),name:S(120),kind:ActionKind,description?:S(1000)|null,parameters?:ActionParameters}
ActionVersion = ActionInput & {id:Id,segment_id:Id,version:Id,requires_unit_trace:boolean}
ActionParameters = {text:S(1500)} for preparation or instruction, {label:S(100)} for record_field or check_item,
                   InspectionSheet for inspection_sheet, BindFinalSn for bind_final_sn, {} for other kinds
OperationTemplate = {id:Id,name:string,step:RouteStep}
Draft = {token:ULID,design:RouteDesign}
SaveReceipt = {request_id:S(64),previous_token:ULID,token:ULID}
RouteView = {revision:Revision,draft:Draft|null,published:FrozenRoute|null,selected_version:Count,
             versions:{version:Id,source:"erp"|"trial",published_at:Time}[]}
TemplateBomRow = {material_id:Id,code:string,name:string,tracking_type:TrackingType,quantity_per_unit:BomQuantity,
                  step_number:Id|null,supply_mode:SupplyMode|null,effective_supply_mode:SupplyMode}
RouteOptions = {lines:Line[],stations:Station[],capabilities:Capability[],crafts:{id:Id,name:string}[],
                materials:(CodeRef & MaterialSource & {tracking_type:TrackingType,producing_revision:string|null,material_type_id:Id|null,material_type_code:string|null,material_type_name:string|null})[],erp_ref:string|null,
                erp_rows:(FrozenBom & {key:KeyId,name:string|null,tracking_type:TrackingType|null,template_supply_mode:SupplyMode|null})[],
                template_bom:TemplateBomRow[],
                actions:ActionVersion[],operation_templates:OperationTemplate[]}
RouteInspection = {valid:false,errors:Record<string,string[]>} |
                  {valid:true,requires_quality:boolean,fingerprint:Sha256,reviewed:boolean,
                   from_previous:boolean,may_publish:boolean,may_approve:boolean,frozen:FrozenRoute}
RouteDesign = {title?:S(120)|null,notes?:S(1500)|null,line_id?:Id|null,source:"erp"|"trial",end_mode?:"standard"|"semi_finished"|null,
               trial_ref?:S(120)|null,fqc?:S(200)[]|null,steps?:RouteStep[]|null,graph?:Graph,bom?:RouteBom[]|null}
RouteStep = {id:KeyId,name?:S(120)|null,number?:Id|null,depends_on?:KeyId[]|null,station_id?:Id|null,
             capability_id?:Id|null,craft_id?:Id|null,responsible?:S(100)|null,
             class?:"general"|"important"|"key"|"special"|null,ipqc_every?:Count|null,
             actions?:RouteAction[]|null,quality_disposition?:DispositionRule|null}
RouteAction = {id:KeyId,action_version_id?:Id|null,parameters?:ActionParameters,depends_on?:KeyId[]|null,
               parallel_preassembly?:PreassemblyTask[]|null,dual_sign?:RouteTask[]|null,test_report?:TestPolicy|null}
RouteTask = {station?:Id|null,capability_id?:Id|null,label?:S(100)|null,responsible?:S(100)|null}
PreassemblyTask = RouteTask & {item_code?:S(100)|null,revision?:S(80)|null,quantity?:Count|null,
                               requires_quality?:boolean,bom_mode?:"module"|"expanded"|null}
DispositionRule = {mode:"quality_review"|"direct_retest"|"rework_retest",target_step_id?:KeyId|null}
TestPolicy = {mode:"device"|"manual",min_reports?:Id,
              measurements?:{id:S(100),unit?:S(30)|null,min?:number|null,max?:number|null}[]}
Graph = {version:1,edges:{from:KeyId,to:KeyId}[],positions?:Record<KeyId,{x:number,y:number}>,
         options?:{id:KeyId,label?:string|null,values?:{id:KeyId,label?:string|null}[],selected?:KeyId|null}[],
         conditions?:{step_id:KeyId,option:KeyId,equals:KeyId}[]}
RouteBom = {step_id:KeyId|null,issue_step_id?:KeyId|null,capture_mode?:TrackingType|null,supply_mode?:SupplyMode,supplier_qty?:Qty,requires_line_sign?:boolean} &
           ({key:KeyId,qty?:Qty} for ERP | {id:Id,revision?:S(80)|null,qty:Qty} for trial)
FrozenRoute = {title:string,notes:string|null,line_id:Id,source:"erp"|"trial",source_ref:string,end_mode?:"semi_finished",
               steps:FrozenStep[],bom:FrozenBom[],direct_bom:FrozenBom[],fqc:string[],graph:Graph|null}
FrozenStep = {id:KeyId,number:Id,name:string,depends_on:KeyId[],station_id:Id|null,capability_id:Id|null,
              craft_id:Id|null,responsible:string,class:string,ipqc_every:Count,critical:boolean,timed:boolean,
              checks:string[],test:boolean,test_report:TestPolicy|null,quality_disposition?:FrozenDisposition|null,
              failure_routing?:FrozenFailureRouting|null,
              actions:{id:KeyId,action_version_id:Id,kind:ActionKind,name:string,parameters:ActionParameters,
                       depends_on:KeyId[],parallel_preassembly:PreassemblyTask[],dual_sign:RouteTask[]}[]}
FrozenBom = {id:Id,code:string,revision:string|null,qty:Qty,step:Id,issue_step?:Id,capture_mode?:TrackingType|null,
             supply_mode?:SupplyMode,supplier_qty?:Qty,requires_line_sign?:false}
ReleaseBom = FrozenBom & {tracking_type:TrackingType,capture_mode:TrackingType}
```

New products default to `finished`. Quick start requires a name unless reusing an active product by code, in which case the existing kind applies. Saving a `semi_finished` product creates or updates the material with the same code in that tenant and marks it active and manufactured. New and unused materials use serial tracking. Existing lots, stock or bindings preserve the tracking mode. A soft-deleted match or a template link to another product returns 422. Creating an active template fills an empty producer link. An initial draft for this product defaults to `end_mode:"semi_finished"`.

Material, category and unit alias reads require `execution.engineer`, `execution.quality` or `tab:materials`. Writes require `execution.engineer` or `tab:materials`. All three lists search code and name or, for aliases, alias and standard unit. Foreign write targets return 404. Tenants can reference shared categories marked `read_only:true`. Only the owning scope may change or delete a category.

Choose an active template from `/materials/reference` in the current tenant. A producer link requires `is_manufactured:true`. Only one active material may link to a given product across all its templates. Duplicate links, including those created by reactivation, and circular BOM dependencies return 422. Deactivating a template requires unlinking or retiring its active manufactured material first. Route details and options expose the latest released producer revision as `materials[].producing_revision`, or `null` when unavailable. When adding or replacing a manufactured trial BOM material, the designer uses the supplied revision first and otherwise fills in this value.

Material codes are unique among live materials in the same tenant. Creation defaults to `pcs` and `none`. Both PUT and PATCH accept partial updates. Omitting the unit leaves it unchanged. A blank or null unit preserves the current unit or falls back to `pcs`. Empty updates, unknown fields, invalid tracking types and duplicate codes return 422. Missing, deleted and foreign materials return 404 on update. A null `material_type_id` clears the category. The default scrap percentage accepts 0–100 with up to two fractional digits. List and create responses return a number, while edit and toggle responses use a two-place decimal string. Each toggle reverses the current state. Deletion returns 422 for a BOM reference or positive available lot quantity. Soft deletion frees the material code for reuse in the same scope.

Category deletion is permanent and returns 422 if any material or inspection plan still references it, including records in the trash. Alias and unit values begin with a letter or digit. Normalized aliases are unique within the tenant. The unit suggestions combine distinct units from aliases, materials and products in that scope.

Preview a proposed change with `GET /api/mes/v1/engineering/materials/{material}/tracking-impact?to=batch` (choose one of `none`, `batch` or `serial`). Both batch endpoints require write access and 1–200 distinct IDs in the current tenant. A missing, deleted or foreign ID returns 404 for the entire selection. The batch preview counts only materials that would change. Its totals sum the per-material counts. The published-route warning counts each revision's latest published route once per material when an explicit capture requirement exceeds the target. Previews write no history.

The single-material `tracking_reason` and batch `reason` are optional and allow up to 500 characters. Omitted or blank reasons are recorded as an empty string. The server locks the selected materials in ID order and checks impact again. Any affected change with `has_impact:true` requires `confirm_impact:true`. Missing required confirmation or an invalid reason returns 422 without partial writes. Each actual change records the impact and actor in `material_tracking_changes` and a `material.tracking_type_changed` event in `audit_logs` in the same transaction. Reapplying the same value adds no history. Batch `updated_count` includes every selected row. History is read-only, newest first, with 25 rows by default and 1–100 per page. [Material controller](../backend/app/Http/Controllers/Api/Mes/Engineering/MaterialMasterController.php) · [Tracking changes](../backend/app/Services/Material/MaterialTrackingChangeService.php)

Template BOM rows store an optional `supply_mode`. `factory_bind` requires factory issue and per-unit binding, `factory_consumable` requires factory issue and order-level receipt, and `supplier_provided` skips both factory issue and station binding. PATCH preserves an omitted field. Sending `null` or an empty string restores automatic selection. Unknown values return 422. The read-only `effective_supply_mode` uses the explicit choice first. In automatic mode, `batch` and `none` select `factory_consumable`. Serial materials, unknown tracking types and child products default to `factory_bind`. The editor sends `null` for child products.

Base BOM spreadsheets support `material_code,component_product_code,quantity_per_unit,scrap_percentage,step_number,per,supply_mode,notes` plus `consumed_at` and `sort_order`. Supply exactly one component code and a quantity. Default `per` to `unit`, keep four fractional digits of native BOM precision and use 0–100 for scrap percentage. A blank or omitted `supply_mode` preserves the current setting on update and selects automatic mode on creation. An invalid choice populates `rows[].errors.supply_mode` and sets `can_import:false`. Identify upserts by component kind and code within the template, reject duplicates and apply the complete valid preview atomically. A concurrent change to the template, including a change to supply mode alone, invalidates the preview with 409 `STALE_PREVIEW`. [Native BOM model](../backend/app/Models/BomItem.php) · [BOM preview and commit](../backend/app/Http/Controllers/Api/Mes/Engineering/BomController.php) · [BOM import](../backend/app/Services/Erp/BomImportService.php) · [Spreadsheet reader](../backend/app/Services/Import/SpreadsheetReader.php)

The route workspace and options return `template_bom` with material rows from the linked template in `sort_order`, then `id` order. Missing templates and templates without material rows produce `[]`. ERP rows carry the matching explicit preset in `erp_rows[].template_supply_mode`, or `null`. They also include material names and tracking types when available, including historical references. The workspace exposes the same rows under `erp_bom.rows` when a snapshot exists. ERP draft seeding and switching to ERP preserve explicit presets, including `factory_bind` for a batch material. The route compiler uses the explicit assignment or ERP row first. For unspecified ERP and trial rows the compiler derives supply from effective capture. Serial capture defaults to `factory_bind`. Batch and no capture default to `factory_consumable` for order-level supply and automatic consumption. Use an explicit `factory_bind` with `capture_mode:"batch"` for per-unit lot scanning, including on serial materials. An explicit `supplier_provided` excludes the row from factory issue and binding. A frozen row without `supply_mode` retains the historical `factory_bind` meaning. The designer offers `capability_id` before `station_id` and asks for confirmation before deleting an edge.

`GET /templates/{id}/bom/snapshots` resolves `code`, `name`, `step`, `step_name` and `tracking_type` on both ERP and trial route BOM snapshot rows. `POST /templates/{id}/bom/sync-from-snapshot` requires `execution.engineer` or both `tab:product_engineering` and `execution.quality`, locks the template and verifies the target `revision_id` belongs to the template in the same tenant, mirrors missing route steps into `template_steps` without overwriting existing steps, aggregates duplicate `material_id` occurrences across steps (summing quantity, binding single-step items to `template_step_id`, storing sorted per-step quantities in `snapshot_steps` with `template_step_id=null` for multi-step items, and keeping the strictest `supply_mode`), and returns `steps_created` and `steps` alongside the updated `bom_items`. Updating a BOM item's `template_step_id` explicitly clears any stale `snapshot_steps`. `mode="replace"` soft-deletes stale material rows while preserving sub-product (`product_type_id`) rows. Passing `sync_template_bom:true` on `PUT /routes/{revision}/draft` runs a `merge` sync into the linked template inside the same save transaction, and new ERP BOM snapshot imports seed an empty linked template BOM automatically without overwriting existing rows.

Bulk classification and trial material selection prefer an explicit preset over tracking-based suggestions. Engineers can override individual rows. An empty trial BOM can import template materials with their effective modes and match `step_number` to the route step number. Unmatched steps remain unassigned. Imported inactive materials display their original code and name until replaced. Route quantities allow three fractional digits. The editor removes extra trailing zeros when submitting a draft and flags any nonzero fourth digit for review.

Drafts permit incomplete fields. Validation returns `valid:false` for a well-formed draft that fails compilation, and 422 for an invalid request shape. At most 60 steps, 24 actions per step, 500 BOM assignments, 30 FQC checks, 240 edges, 12 graph options, 1 parallel preassembly task and 2 dual-sign tasks per action. Graph dependencies must be acyclic, option references must resolve, and active graph variants must satisfy station and quality rules. ERP BOM rows assign snapshot keys to steps. Trial BOMs use an independent product revision with no published ERP BOM and explicit material/quantity rows. Revision codes match `^[A-Za-z0-9.-]+$` and a linked template has the same parent product. [Route references](../backend/app/Http/Controllers/Api/Mes/Engineering/RouteVersionController.php) · [Route input rules](../backend/app/Services/Execution/RouteDesignInput.php)

ERP and trial drafts accept `design.bom[].capture_mode` independently of `supply_mode`. Missing, null and blank values inherit the material setting. The compiler omits inherited capture from the frozen route and preserves explicit choices, even when equal to the master. Unknown values fail draft validation with 422. A requirement above the master (`none` < `batch` < `serial`) can be saved for correction but blocks publication. `GET /routes/{revision}/inspection` returns HTTP 422 for this violation with field errors at `bom.{index}.capture_mode`. Editing the route or the template's supply default never changes the material master.

At preflight and release, [ReleaseService](../backend/app/Services/Execution/ReleaseService.php) rechecks explicit choices against the current tenant's materials. A downgrade below the required level blocks release with 422. The execution plan freezes `ReleaseBom` rows in `bom` and, when present, `direct_bom`. Here `tracking_type` is the master value at release and `capture_mode` is the resolved requirement. Later edits affect new releases only. Units already launched keep their own release even after a change to the remaining quantity. The native work-order BOM, terminal and voucher responses expose the effective mode as both `tracking_type` and `capture_mode`, with the frozen master in `material_tracking_type`. Legacy rows without snapshots fall back to the live master.

For both ERP and trial designs, `RouteDesignInput` and [RouteVersionController](../backend/app/Http/Controllers/Api/Mes/Engineering/RouteVersionController.php) accept `design.bom[].requires_line_sign`. Omission or `true` requires a separate production signer. Explicit `false` authorizes automatic receipt at issue. The frozen BOM records only the override, preserving existing default fingerprints. Omit the setting for `supply_mode="supplier_provided"`, where it has no effect.

The route designer queues distinct snapshots for `PUT /api/mes/v1/engineering/routes/{revision}/draft`. This alias also returns `inspection:RouteInspection`. It waits for a matching `request_id` and `previous_token` before sending the next snapshot with `save.token`. A failed save stops the queue. Only the acknowledged snapshot becomes the saved baseline, so later edits stay dirty.

There is one version-0 draft per revision. Compare the ULID under lock before comparing the design. An identical save with the current ULID retains it. A changed save rotates it. Persist the `save` receipt in that transaction, scoped to tenant, revision and actor, and return the exact committed pair even if a later edit commits before the response arrives. A save using an old token gives `STALE_DRAFT` even if the submitted body now matches. Use a fresh `request_id` for every distinct edit submitted. After an uncertain save, recover the receipt through the read endpoint and reload the current draft before retrying. The compiler fingerprints normalized quality conditions, including explicit capture on covered BOM rows, and excludes layout-only positions. Valid drafts currently return `requires_quality:false` and engineers can publish directly. Publish freezes the next version and leaves released orders on their existing snapshot. [Draft state and approval](../backend/app/Services/Execution/RouteDesignService.php) · [Route compiler](../backend/app/Services/Execution/RouteCompiler.php) · [Standard action versions](../backend/app/Services/Execution/StandardActions.php)

For newly structured action parameters, canonicalize nested objects by sorting keys recursively and keep arrays ordered. Use validated JSON numbers, booleans and strings, with absent optional keys omitted. Include field IDs, types, validation limits, pass values, photo and signature policy, and SN restrictions in the fingerprint's quality conditions where the action gates a quality-controlled result. Recompute the fingerprint when publishing within the draft lock.

## Planning

| Method | Path relative to `/api/mes/v1/planning` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/work-orders` | `List & {status?:OrderStatus,line_id?:Id,revision_id?:Id,sales_line_id?:Id}` | `Page<Order>` |
| GET | `/orders` | `List & {status?:OrderStatus,line_id?:Id,revision_id?:Id,sales_line_id?:Id}` | `Page<Order>` |
| GET | `/readiness-preview` | `{revision_id:Id,quantity:Id,line_id?:Id\|null}` · quantity 1–999999 | `ReadinessPreview` |
| POST | `/orders` | `PlanInput` | `{group_id:Id,orders:Order[],warning:string\|null,voucher_ids:Id[],vouchers:Voucher[]}` · 201 on creation, 200 on replay |
| PATCH | `/orders/{workOrder}/erp-binding` | `ErpBinding` | `Order` |
| GET | `/work-orders/{id}` | — | `OrderDetail` |
| GET | `/release-options` | — | `{lines:Line[],revisions:{id:Id,line_ids:Id[],label:string}[]}` |
| POST | `/work-orders/release` | `ReleaseInput` | `{group_id:Id,orders:Order[],warning:string\|null,voucher_ids:Id[]}` · 201 on creation, 200 on replay |
| GET | `/erp-sales-lines` | `{order_no:S(80),revision_id?:Id}` | `{id:Id,order_no:string,line_no:string,revision_id:Id,remaining:Count}[]` |
| POST | `/work-orders/{id}/adjust-unlaunched` | `{request_key:S(64),reason:S(1500)} & ({new_target:Count,cancel_remaining?:false}\|{cancel_remaining:true})` | `{order:Order,previous_target:Count,new_target:Count,removed_qty:Count,request_key:string,voucher_ids:Id[]}` |

```text
OrderStatus = "PENDING"|"ACCEPTED"|"IN_PROGRESS"|"BLOCKED"|"PAUSED"|"CHANGE_HOLD"|"DONE"|"REJECTED"|"CANCELLED"
Order = {id:Id,order_no:string,status:OrderStatus,revision_id:Id|null,product:CodeRef,line_id:Id|null,
         erp_project_no:string|null,erp_job_nos:string[],
         release_id:Id|null,route_version:Id|null,group_id:Id|null,sales_line_id:Id|null,sales_order:string|null,
         planned_qty:Count,launched_qty:Count,unlaunched_qty:Count,completed_qty:Count,due_date:Date|null,
         launch_capacity:Count,can_batch_launch:boolean,can_print_labels:boolean}
OrderDetail = Order & {batches:{id:Id,lot_number:string,target_qty:Count,status:string}[],
                       voucher_ids:Id[],allowed_actions:("adjust_unlaunched"|"view_traveler")[]}
ReadinessPreview = {revision_id:Id,quantity:Id,line_id:Id,is_ready:boolean,total_items:Count,
                    shortage_items_count:Count,binding_shortage_count:Count,consumable_shortage_count:Count,
                    steps:ReadinessPreviewStep[]}
ReadinessPreviewStep = {step_no:Id,step_name:string|null,step_stage:string|null,ready_count:Count,
                        shortage_count:Count,items:ReadinessPreviewItem[]}
ReadinessPreviewItem = {material_id:Id,material_code:string,material_name:string|null,material_revision:string|null,
                        supply_mode:"factory_bind"|"factory_consumable",required_qty:number,order_required_qty:number,
                        warehouse_available_qty:number,substitute_qty:number,shortage_qty:number,status:"ready"|"warehouse_shortage"}
ReleaseInput = {order_no:S(100),revision_id:Id,sales_order?:S(80)|null,sales_line_id?:Id|null} &
               ({line_id:Id,quantity:Id} | {splits:{line_id:Id,quantity:Id}[]})
ErpBinding = {erp_project_no?:S(100)|null,erp_job_nos?:S(100)[]|null}
PlanInput = {plan_ref:S(100),revision_id:Id,sales_order?:S(80)|null,sales_line_id?:Id|null,
             planned_start_at?:Time|null,erp_project_no?:S(100)|null} &
            ({line_id:Id,quantity:Id,erp_job_nos?:S(100)[]} | {splits:{line_id:Id,quantity:Id,erp_job_nos?:S(100)[]}[]})
```

`POST /api/mes/v1/planning/orders` accepts `order_no` as an alias for `plan_ref`. If both are present they must match. The optional ERP project covers all splits. Top-level `erp_job_nos` and `splits` are mutually exclusive. Sending a non-empty job list at the top level with `splits` returns 422. For split plans, send each line's jobs in `splits.*.erp_job_nos`. Supply at most 200 jobs per order. Trim and deduplicate jobs in first-seen order. Within one tenant, a job cannot belong to multiple non-cancelled orders. Job count may differ from planned quantity. Include the original binding when replaying the plan.

`PATCH /api/mes/v1/planning/orders/{workOrder}/erp-binding` requires `edit work orders` and access to the order. Cancelled orders reject edits. Omitted fields retain their values. Pass `null` to clear the project or `[]` to clear the jobs. A supplied array replaces the whole list. Planning and voucher list searches accept ERP project and job numbers in `q`. The traveler returns the binding in `order`, and the voucher detail returns it in `work_order`.

Use `launch_capacity` to determine how many units can be generated. It includes authorized replacements for scrapped units. The two capability flags reflect the caller's batch label permission, and `can_batch_launch` also requires an accepted or in-progress order.

Release requires `create work orders` and the work-order create policy. Each split is a distinct available line compatible with the selected released revision. Quantity is 1–999999 per line. Use the plan reference within tenant as the replay key for the normalized revision, sales line and splits. Create and lock one order per line atomically, sorting lines by ID before assigning suffixes `-01`, `-02`, and so on. A sales line must match the revision and active ERP snapshot. Preserve the service warning for quantities above ERP sales-line remainder. Order release creates the matching `auto_on_release` vouchers in the same transaction, one per order and source warehouse with material demand. Reducing the plan updates demand on these vouchers even after issue or receipt. Return excess stock through the line return workflow. `new_target` must be below the current target and at least the launched quantity. Cancellation sets the target to the launched quantity and retains all launched unit records. The page exposes explicit release, line splits and plan adjustment. It has no auto-scheduling UI. [Work-order planning](../backend/app/Services/Execution/WorkOrderPlanService.php) · [Release snapshots](../backend/app/Services/Execution/ReleaseService.php) · [Existing sales lookup](../backend/app/Http/Controllers/Web/Operator/ExecutionController.php)

## Warehouse

### Purchase intake and opening stock

| Method | Path relative to `/api/mes/v1/warehouse` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/deliveries` | `List & {supplier_code?:S(80),delivery_no?:S(80),lot_code?:S(100)}` | `Page<Receipt>` |
| GET | `/deliveries/lookup` | `{supplier_code:S(80),delivery_no:S(80)}` | `{header:DeliveryHeader,rows:DeliveryRow[],recorded:string[],snapshot_at:Time\|null}` |
| GET | `/purchase-lines` | `{supplier_code:S(80),order_no:S(80),material_code:S(100)}` | `PurchaseLine[]` |
| POST | `/deliveries/stage` | `{header:DeliveryHeader,rows:DeliveryRow[]}` | `{token:Token,expires_at:Time,header:DeliveryHeader,rows:StagedDeliveryRow[],can_commit:boolean}` |
| POST | `/deliveries/commit` | `Key`, `{token:Token}` | `{header:DeliveryHeader,receipts:Receipt[]}` · 201 on creation, 200 for existing identical delivery |
| GET | `/receipts/{id}/label` | — | `application/pdf` |
| POST | `/receipts/{id}/putaway` | `Key`, `{lot_code:S(100),location_code:S(100),serials?:S(100)[],serials_by_lot?:S(100)[][]}` | `{receipt:Receipt,stock_document:StockDoc}` |
| GET | `/opening-stock` | `List & {state?:OpeningState,reference?:S(100)}` | `Page<OpeningCount>` |
| POST | `/opening-stock/preview` | `OpeningInput` | `{token:Token,expires_at:Time,normalized:OpeningInput,material:CodeRef\|null,location:Bin\|null,warehouse:string\|null}` |
| POST | `/opening-stock/confirm` | `Key`, `{token:Token}` | `OpeningCount` · 201 on creation, 200 for review or an existing identical count |

```text
DeliveryHeader = {supplier_code:S(80),delivery_no:S(80),delivery_date?:Date|null}
DeliveryRow = {delivery_line_no:S(40),organization_code?:S(40)|null,order_no:S(80),purchase_line_no?:S(40)|null,
               material_code:S(100),material_revision?:S(80)|null,expected_qty:Qty+,received_qty:Qty,
               supplier_lots?:{reference:S(100),quantity:Qty+}[]}
StagedDeliveryRow = DeliveryRow & {purchase_line_id:Id|null,status:"ready"|"recorded"|"error",
                                  receipt_id:Id|null,errors:Record<string,string[]>}
PurchaseLine = {id:Id,organization_code:string|null,order_no:string,line_no:string,supplier_code:string,
                project_no:string|null,revision:string|null,ordered_qty:Qty,
                material:CodeRef & {unit_of_measure:string,default_intake_mode:IntakeMode|null},
                remaining_qty:Qty,receivable:boolean,closed_at:Time|null,close_reason:string|null,snapshot_at:Time|null}
Receipt = {id:Id,header:DeliveryHeader,row:DeliveryRow,purchase_line_id:Id|null,inspection_id:Id|null,
           material:(CodeRef & {unit_of_measure:string,tracking_type:TrackingType,default_intake_mode:IntakeMode|null})|null,
           intake_mode:IntakeMode|null,
           received_at:Time,put_away_at:Time|null,stock_document_id:Id|null,label_url:URL|null,
           receiving_state:string,can_put_away:boolean,lot_code:string|null,
           putaway_batches:{reference:string|null,quantity:Qty}[]}
OpeningState = "pending"|"frozen"|"cleared"
OpeningInput = {source_reference:S(100),source_row:S(80),review_id?:Id|null,material_code?:S(100)|null,
                revision?:S(80)|null,no_revision?:boolean,location_code?:S(100)|null,lot_number?:S(100)|null,
                serial_labels?:S(10000)|null,original_label?:S(500)|null,quantity?:Qty|null,
                quality_state:OpeningState,quality_reference?:S(500)|null,notes?:S(500)|null}
OpeningCount = {id:Id,source_reference:string,source_row:string,quality_state:OpeningState,
                initial_count:OpeningInput,review_count:OpeningInput|null,initial_unit:string|null,review_unit:string|null,
                lot_id:Id|null,stock_document_id:Id|null,recorded_by:ActorRef,reviewed_by:ActorRef|null,
                created_at:Time,reviewed_at:Time|null}
```

Keep scanned rows bound to the staged supplier and delivery, with unique delivery line numbers. Supplier lots total the received quantity when entered and may repeat across different rows. A zero receipt has no stock to put away. Preview is read-only and its token binds actor, tenant, normalized rows, snapshot and expiry for 30 minutes. Commit verifies current purchase-line eligibility and locks affected rows before registering all receipts or rolling back all new work. Existing identical rows may be returned on replay. A changed committed row conflicts. Receipt labels are same-origin URLs for printable receipts. Putaway verifies the physical lot and destination scans after applicable clearance. Use `serials` for a single serial-tracked lot or `serials_by_lot` in `putaway_batches` order for splits, with exact approved counts. Putaway posts one receipt document with a line per accepted lot. Opening stock requires material, location, original label, quantity and quality reference for `frozen` or `cleared`. A `pending` count can preserve incomplete evidence. Only a `cleared` count posts usable stock, and clearing requires `inspections.disposition`. Retain initial and review evidence independently. [Receiving controller](../backend/app/Http/Controllers/Web/Operator/PurchaseReceivingController.php) · [Atomic delivery intake](../backend/app/Services/Warehouse/PurchaseDeliveryIntakeService.php) · [Opening stock](../backend/app/Services/Warehouse/OpeningStockService.php)

### Formal material vouchers, inventory and ERP reconciliation

| Method | Path relative to `/api/mes/v1/warehouse` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/vouchers` | `List & {work_order_id?:Id,warehouse_id?:Id,source?:VoucherSource,status?:VoucherStatus}` | `Page<Voucher>` |
| POST | `/vouchers` | `Key`, `VoucherInput` | `Voucher` · 201 |
| GET | `/vouchers/{voucher}` or `/material-vouchers/{voucher}` | — | `Voucher` |
| GET | `/vouchers/{voucher}/prep-list` | `{mode?:"summary"\|"by_job"\|"by_workstation"}` | `PrepList` |
| GET | `/vouchers/{voucher}/prep-list/export` | `{mode?:"summary"\|"by_job"\|"by_workstation",format?:"xlsx"\|"csv"\|"pdf"}` | XLSX file, UTF-8 CSV with BOM, or A4 PDF |
| GET | `/vouchers/{voucher}/outbound-pdf` | `{transfer_ids?:Id[]\|string,disposition?:"inline"\|"attachment"}` | A4 warehouse outbound slip PDF |
| POST | `/vouchers/{voucher}/batch-issue` | `{reference:S(48),items:BatchIssueItem[]}` | Updated `Voucher` + `last_issued_transfer_ids`, `outbound_pdf_url` |
| POST | `/vouchers/{voucher}/lines/{line}/issue` | `{lot:S(100),quantity:Qty+,reference?:S(100),substitute_approval_id?:Id,serials?:S(100)[]}` | `Voucher` + `last_issued_transfer_ids`, `outbound_pdf_url` |
| POST | `/vouchers/{voucher}/lines/{line}/receive` | `{transfer_id?:Id,lot:S(100),quantity:Qty,discrepancy_reason?:S(1500)}` | `Voucher` |
| POST | `/vouchers/{voucher}/batch-receive` | `{mode?:"all",transfer_ids?:Id[],line_ids?:Id[],items?:{transfer_id:Id}[]}` | `Voucher` + `batch_result` |
| POST | `/vouchers/{id}/cancel` | `{reason:S(1500)}` | `Voucher` |
| POST | `/vouchers/{voucher}/erp-voucher` | `{erp_voucher_no?:S(128)\|null,erp_sync_status?:"pending"\|"posted"\|"discrepancy"\|"not_required",erp_notes?:S(1500)\|null}` | `Voucher` |
| GET | `/vouchers/{voucher}/erp-dispatches` | `{q?:S(100)}` | `VoucherDispatchPreview` |
| POST | `/vouchers/{voucher}/erp-dispatches/sync` | `{group_key:S(160),external_references:S(100)[],mode?:"import"\|"reconcile",bind_erp_job?:boolean,notes?:S(1000)\|null}` | `Voucher` + `sync_batch_id`、`sync_batch`、`missing_serial_lots`、`missing_serial_summary` |
| POST | `/vouchers/{voucher}/erp-dispatches/rollback` | `{batch_id:Id,reason:S(500)}` | `Voucher` |
| GET | `/inventory/materials` | `List & {scope?:"raw"\|"semi_finished"\|"all",warehouse_id?:Id,bin_id?:Id,material_id?:Id,status?:LotStatus}` | `Page<RawStock>` |
| GET | `/inventory/finished-goods` | `List & {warehouse_id?:Id,bin_id?:Id,product_id?:Id,serial?:S(100)}` | `Page<FinishedStock>` |
| POST | `/warehouses` | `{code:S(50),name:S(255),kind:WarehouseKind,description?:S(1500)\|null,is_default?:boolean}` | `InventoryWarehouse & {description:string\|null,is_active:boolean}` · 201 |
| GET | `/bins` | `List & {warehouse_id?:Id,is_active?:boolean,is_quarantine?:boolean}` | `Page<Bin>` with `meta.warehouses:InventoryWarehouse[]` |
| POST | `/bins` | `BinInput & {warehouse_id:Id}` | `Bin` · 201 |
| PUT | `/bins/{bin}` | `Patch<BinInput>` | `Bin` |
| GET | `/returns` | `List & {voucher_id?:Id,work_order_id?:Id}` | `Page<MaterialReturn>` |
| POST | `/returns` | `Key`, `{voucher_id:Id,transfer_id:Id,lot:S(100),quantity:Qty+,reference:S(100),reason:S(1500)}` | `MaterialReturn` · 201 |
| GET | `/extra-requests` | `List & {work_order_id?:Id,status?:ExtraRequestStatus}` | `Page<ExtraRequest>` |
| POST | `/extra-requests` | `Key`, `{work_order_id:Id,material_id:Id,material_revision?:S(80)\|null,quantity:Qty+,reason:S(1500)}` | `ExtraRequest` · 201 |
| POST | `/extra-requests/{id}/approve` | `Key`, `{side:"engineering"\|"quality"}` | `ExtraRequest` |
| GET | `/substitutes` | `List & {work_order_id:Id,release_id:Id,include_inactive?:boolean}` | `Page<Substitute>` |
| POST | `/substitutes` | `Key`, `SubstituteInput` | `Substitute` · 201 |
| POST | `/substitutes/{id}/quality-confirm` | `Key`, `{quality_reference:S(150)}` | `Substitute` |
| POST | `/substitutes/{id}/revoke` | `Key`, `{reason:S(1500)}` | `Substitute` |
| GET | `/erp/reconciliation` | `List & {warehouse_id?:Id,work_order_id?:Id,type?:StockDocType,unsynced_only?:boolean}` | `{erp_sync:ErpSync,stock_documents:ReconciliationDoc[]}` with page `meta` for the documents |
| POST | `/erp/stock-documents/{document}/reconcile` | `{erp_reference:S(128),erp_notes?:S(1500)\|null}` | `ReconciliationDoc` |
| POST | `/erp/sync` | `{source?:"all"\|"inventory"\|"stock"\|"receiving"\|"material_dispatch"\|"finished_outbound"\|"purchase"\|"bom"\|"sales"}` | `ErpSyncRun` |
| GET | `/erp/sync-runs/{run}` | — | `ErpSyncRun` including `summary` and `error_samples` |

```text
VoucherSource = "auto_on_release"|"production_request"|"emergency_reissue"
VoucherStatus = "requested"|"picking"|"issued"|"partial_received"|"received"|"discrepancy"|"closed"|"cancelled"
VoucherInput = {work_order_id:Id,release_id?:Id,warehouse_id?:Id|null,source:"production_request",notes?:S(1500)|null,
                priority?:"normal"|"urgent",lines:{material_id:Id,material_revision?:S(80)|null,quantity:Qty+,step_no?:Id}[]}
Voucher = {id:Id,voucher_no:string,work_order_id:Id,release_id:Id|null,warehouse_id:Id|null,
           warehouse:{id:Id,code:string,name:string}|null,voucher_type:VoucherSource,
           status:VoucherStatus,notes:string|null,bad_part_case_id:Id|null,lines:VoucherLine[],
           cancelled_reason:string|null,erp_sync_status:ErpState,execution_transfers:Transfer[],erp_sync_batches:VoucherDispatchBatch[]}
VoucherDispatchPreview = {configured:boolean,message:string|null,recommended_mode:"import"|"reconcile",
           has_pending_issue:boolean,voucher_has_erp_jobs:boolean,auto_sync_candidate_group_key:string|null,
           candidates:VoucherDispatchGroup[],sync_batches:VoucherDispatchBatch[]}
VoucherDispatchGroup = {group_key:string,label:string,match_type:"exact"|"suggested"|"other",
           erp_voucher_no:string|null,erp_job_no:string|null,erp_project_no:string|null,issued_at:Time|null,
           matched_line_count:Count,total_row_count:Count,eligible_row_count:Count,other_work_order_no:string|null,
           can_bind_erp_job:boolean,project_match:boolean,rows:VoucherDispatchRow[]}
VoucherDispatchRow = {external_reference:string,material_code:string,material_name:string|null,material_revision:string|null,
           lot_number:string,quantity:Qty,unit_of_measure:string|null,warehouse_code:string|null,issued_at:Time|null,
           serials_count:Count,matched_line_id:Id|null,matched_line_no:Id|null,line_pending_qty:Qty|null,
           eligible:boolean,ineligible_reason:string|null}
VoucherDispatchBatch = {id:Id,mode:"import"|"reconcile",match_type:"exact"|"suggested"|"manual"|"global",
           erp_voucher_no:string|null,erp_job_no:string|null,erp_project_no:string|null,bound_erp_job_no:string|null,
           voucher_nos:string[],external_references:string[],transfer_count:Count,snapshot_rows:object[],
           synced_at:Time,synced_by_name:string|null,rolled_back_at:Time|null,rolled_back_by_name:string|null,
           rollback_reason:string|null,can_rollback:boolean,rollback_blocked_reason:string|null}
IssueClassification = {supply_mode:SupplyMode,is_consumable:boolean,tracking_type:TrackingType|null,
                       capture_mode:TrackingType|null,material_tracking_type:TrackingType|null}
VoucherLine = IssueClassification & {id:Id,line_no:Id,material_id:Id,material_code:string,material_name:string,
               material_revision:string|null,step_no:Id|null,issue_step_no:Id|null,delivery_step_no:Id|null,
               install_step_name:string|null,uom:string,
               qty_requested:Qty,qty_issued:Qty,qty_received:Qty,qty_discrepancy:Qty,qty_written_off:Qty,
               qty_returned:Qty,per_unit_qty:Qty|null,requires_line_sign:boolean,over_issued_qty:Qty,
               available_lots:IssueLot[],execution_transfers:Transfer[]}
IssueLot = {id:Id,lot_number:string,material_id:Id,revision:string|null,warehouse_id:Id|null,
            warehouse_code:string|null,warehouse_name:string|null,quantity_available:Qty,
            tracking_type:TrackingType|null,registered_serial_count:Count,free_serial_count:Count,serial_deficit:Count,
            substitute_approval_ids:Id[]}
BatchIssueItem = {line_id:Id,lot:S(100),quantity:Qty+,substitute_approval_id?:Id|null,serials?:S(100)[]}
Transfer = {id:Id,material_lot_id:Id,lot:string,quantity:Qty,received_qty:Qty|null,supplemented_qty:Qty,
            written_off_qty:Qty,returned_qty:Qty,returnable_qty:number,substitute_approval_id:Id|null,
            stock_document_id:Id,issued_at:Time,signed_at:Time|null,auto_signed:boolean}
LotStatus = "received"|"quarantine"|"released"|"consumed"|"expired"|"rejected"
WarehouseKind = "raw_material"|"semi_finished"|"finished_goods"|"mixed"
InventoryWarehouse = CodeRef & {kind:WarehouseKind,is_default:boolean}
BinInput = {code:S(128),name:S(160),is_active?:boolean,is_quarantine?:boolean}
Bin = {id:Id,warehouse_id:Id,code:string,name:string,is_active:boolean,is_quarantine:boolean}
RawStock = {id:Id,material:CodeRef & {tracking_type:TrackingType},serial_pool:SerialPool|null,
            lot_number:string,warehouse_id:Id|null,warehouse:CodeRef|null,bin_id:Id|null,bin:Bin|null,
            revision:string|null,unit_of_measure:string,status:LotStatus,is_held:boolean,on_hand_qty:Qty|null,
            quantity_available:Qty,semi_finished_units?:{id:Id,serial_no:string,work_order_id:Id,order_no:string}[]}
FinishedStock = {id:Id,product:CodeRef,unit_id:Id,serial:string,warehouse_id:Id,bin_id:Id|null,status:string,
                 carton_id:Id|null,pallet_id:Id|null,stock_document_id:Id|null}
MaterialReturn = AuditRef & {id:Id,voucher_id:Id,transfer_id:Id,lot:string,quantity:Qty+,reference:string,
                             reason:string,stock_document_id:Id}
ExtraRequestStatus = "pending"|"approved"|"fulfilled"
ExtraRequest = AuditRef & {id:Id,work_order_id:Id,material_id:Id,material_revision:string|null,quantity:Qty+,reason:string,
                           status:ExtraRequestStatus,engineering_by:ActorRef|null,quality_by:ActorRef|null}
SubstituteInput = {work_order_id:Id,release_id:Id,bom_line:{step:Id,material_id:Id,revision?:S(80)|null},
                   scope:"long"|"order",actual_material_code:S(100),actual_revision?:S(80)|null,
                   primary_quantity:Qty+,actual_quantity:Qty+,valid_from:Date,valid_until?:Date|null,
                   engineering_reference:S(150),requires_quality:boolean,reason:S(1500)}
Substitute = SubstituteInput & {id:Id,status:"pending_quality"|"active"|"revoked"|"expired",
                                quality_reference:string|null,engineering_by:ActorRef,quality_by:ActorRef|null}
ErpState = "pending"|"acknowledged"|"failed"|"not_applicable"
ErpDomain = "inventory"|"receiving"|"material_dispatch"|"finished_outbound"|"purchase"|"bom"|"sales"
ErpSyncScope = "all"|"stock"|ErpDomain
ErpSyncStatus = {configured:boolean,auto_sync_enabled:boolean,interval_minutes:Count,max_age_hours:Count,
                 last_success_at:Time|null,failed_at:Time|null,last_error:string|null,
                 latest_job:ErpRunInfo|null,recent_runs:ErpRunInfo[]}
ErpSync = ErpSyncStatus & {sources:ErpSource[]}
ErpSource = {source:ErpDomain,snapshot_at:Time|null,
             condition:"current"|"missing"|"stale"|"unavailable"}
ErpRunInfo = {id:Id,trigger:"schedule"|"manual"|"cli",triggered_by:Id|null,source_scope:ErpSyncScope,
              status:"running"|"succeeded"|"partial"|"failed",started_at:Time,finished_at:Time|null,
              duration_ms:Count|null,snapshot_at:Time|null,sha256:Sha256|null,error_message:string|null,
              summary:Partial<Record<ErpDomain,ErpDomainCounts>>|[]|null}
ErpSyncRun = ErpRunInfo & {error_samples:ErpErrorSample[]}
ErpDomainCounts = {received_rows:Count,imported:Count,updated:Count,skipped:Count,errors:Count}
ErpErrorSample = {domain:ErpDomain,row:Id,ref:string|null,message:string}
StockDocType = "material_issue"|"material_receipt"|"product_receipt"|"product_issue"
StockDoc = {id:Id,document_no:string,type:StockDocType,status:"draft"|"posted"|"cancelled",
            warehouse_id:Id,work_order_id:Id|null,posted_at:Time|null,erp_reference:string|null,
            erp_synced_at:Time|null,erp_status:ErpState,
            lines:{id:Id,material_id:Id|null,product_type_id:Id|null,material_lot_id:Id|null,quantity:Qty+}[]}
ReconciliationDoc = Omit<StockDoc,"lines"> & {work_order:{id:Id,order_no:string}|null,
                     voucher:{id:Id,voucher_no:string}|null,manual_reconcile:ManualReconciliation|null,
                     manual_reconciled:boolean,manual_erp_reference:string|null,manual_reconciled_at:Time|null}
ManualReconciliation = {erp_reference:string,erp_notes:string|null,recorded_at:Time,recorded_by:Id}
```

A formal voucher groups material demands and their warehouse handoffs against a released order snapshot. The create endpoint takes `production_request`. Release creates `auto_on_release` vouchers and the quality case creates `emergency_reissue` vouchers. Use separate records for voucher, transfer and posted stock document. Issue checks the requested remainder, eligible lot/bin, approved substitute and availability, then posts the stock document and records the transfer atomically. Receipt records scanned quantities against issued lines and uses an authorized production signer. Warehouse and production receipts are distinct custody events. Material becomes consumable only after confirmed receipt and required quality clearance. Keep shortages visible. A receipt with a lower count records a discrepancy against its transfer. Allow cancellation only before posting stock. Return eligible unused signed quantity through a compensating receipt. Extra requests need separate engineering and quality approval before their demand extends issue capacity. Manual reconciliation records evidence against a posted stock document. Its reference is fixed once recorded, and its notes can be edited while the receipt is pending. Only an ERP acknowledgment sets `erp_synced_at` and changes `erp_status` to `acknowledged`. [Handoff and returns](../backend/app/Services/Execution/MaterialHandoffService.php) · [Substitutes](../backend/app/Services/Execution/SubstituteApprovals.php) · [Stock documents](../backend/app/Services/Warehouse/StockDocumentService.php) · [ERP acknowledgments](../backend/app/Http/Controllers/Api/V1/Erp/StockDocumentExportController.php) · [ERP snapshot health](../backend/app/Services/Execution/ErpSnapshotStatus.php)

Release vouchers include binding lines and positive-quantity `factory_consumable` lines. Consumables have `is_consumable:true` and follow warehouse issue and receipt without gating unit launch, start or completion. Supplier-provided lines stay outside factory issue. The voucher preserves the supply mode, consumable flag and release tracking fields. A lot in `available_lots` reports its current material tracking type. Use the line's `capture_mode` for the requested material, even if that lot now reports a different value.

Production requests exclude `supply_mode:"supplier_provided"` rows. For regular and emergency vouchers, the remaining issue allowance in primary units is `max(0, qty_requested - qty_issued + qty_written_off + qty_returned)`. Use the server-calculated `returnable_qty` for each signed transfer. A zero balance blocks a return, including quantities reserved by work in progress.

`GET /api/mes/v1/warehouse/vouchers/{id}` exposes the frozen policy from `execution_material_voucher_lines.requires_line_sign` on each line (default `true`). If it is `false`, warehouse issue or ERP dispatch records full receipt in the same transaction and sets `execution_transfers.auto_signed=true`. Auto-signed transfers need no further line scan. Check `auto_signed` independently of `issued_source`, since ERP issues may also require manual receipt.

`per_unit_qty` gives the material demand for one finished unit when available. On non-emergency vouchers the warehouse can fill one or more sets. Multiply the set count by the per-unit quantity, round to four decimal places and limit the primary issue to the outstanding quantity and available lot stock.

`POST /api/mes/v1/warehouse/vouchers/{voucher}/batch-issue` requires `receiving.receive`. Send a reference prefix and 1–100 selected items. Use the voucher line ID, lot number, positive quantity (number or decimal string with up to four decimal places) and the approved substitution ID when applicable. The server applies the single-line checks to every item in one transaction and returns the updated detail in `data`. A validation error rolls back the batch. Keep the reference and item order unchanged when retrying the same request because the server appends the one-based item position to the reference.

For `factory_bind` lines with `capture_mode:"serial"` (or an approved substitute whose actual material is serial-tracked), `issue` and `batch-issue` require positive integer quantities and check the lot's usable registered part SN pool (`registered_serial_count`, `free_serial_count`, `serial_deficit`) under the lot lock. When existing free SNs already cover `outstanding_binding + quantity`, `serials` must be omitted or empty; otherwise `serials` must supply the exact missing count of unique, unclaimed part SNs (each at most 100 chars), which are atomically created as `SerialUnit` records linked to `received_lot_id`. Consumable and non-serial issues reject `serials`. A batch capture on a serial material leaves the lot’s SN pool unchanged at issue and installation. On an idempotent retry with the same dispatch `reference`, submitted `serials` must match the original registered SN set regardless of order.

Work-order plan reductions, including reductions and cancellations applied through change requests, lower each `auto_on_release` line's `qty_requested` to the revised plan demand. This also applies to already-issued vouchers and those in `received` status. Posted movements remain intact. The line exposes excess net-issued stock as `over_issued_qty = max(0, qty_issued - qty_written_off - qty_returned - qty_requested)`. Use the production line return workflow for eligible excess stock.

Cancellation requires an open voucher with no prior issue. Users with `receiving.receive` can cancel all three voucher types, including `auto_on_release`. Without that permission, users with `execution.operate` or `execution.material_sign` can cancel only `production_request` and `emergency_reissue` vouchers.

Warehouse and bin writes require `Admin` or `Warehouse Manager`. Warehouse codes are unique within a tenant among active and inactive records excluding soft deletes. Creating a default warehouse replaces the previous default of that kind in the same transaction. Only raw-material and mixed warehouses accept quarantine bins, raw receiving and opening stock. ERP material lot imports cannot overwrite semi-finished receipts. A successful reinspection can restore the original lot in its semi-finished warehouse. All lines of a material document for a semi-finished warehouse must be manufactured at both draft creation and posting.

The default `raw` inventory scope includes raw-material and mixed warehouses and legacy lots without a warehouse. Receipts tagged `semi_finished_receipt` belong to `semi_finished` even if they predate the dedicated warehouse. This scope includes all semi-finished warehouses and adds `semi_finished_units` for eligible, uninstalled SNs. A blocked, held, depleted or otherwise unavailable lot has no eligible links. Issue reserves a quantity until a specific SN is bound, so use `quantity_available` for the balance. The `all` scope removes the warehouse filter. Other filters and pagination apply in every scope.

Manual issue requires `receiving.receive`. Receipt requires `execution.material_sign` on the order's line. The signer must differ from any identified issuer. A voucher's `warehouse_id` (and `warehouse:{id,code,name}`) acts only as an advisory preferred warehouse (defaulting to the order line's `warehouse_id`, or an explicit tenant raw-material/mixed `warehouse_id` on `production_request`). `available_lots` returns eligible lots across all active raw-material, semi-finished and mixed warehouses in the tenant (sorting the preferred warehouse first and exposing `warehouse_code` and `warehouse_name`), and `issue`/`batch-issue` accepts eligible lots from these warehouses in the tenant without locking cross-warehouse dispatch. Voucher states include `picking` for partial issue, `issued` for fully issued demand awaiting signatures, `partial_received` for incomplete receipt, `discrepancy` for unresolved shortages, and `received` for fully settled receipt. The independent `erp_sync_status` is one of `pending`, `posted`, `discrepancy`, `not_required`. Preserve `erp_voucher_no` and `erp_notes`. A posted ERP document can still have unsigned transfers.

### Material serial registration and reconciliation

| Method | Path | Request | Response data |
| --- | --- | --- | --- |
| GET | `/api/mes/v1/warehouse/lots/{lot}/serials` | — | `LotSerials` |
| POST | `/api/mes/v1/warehouse/lots/{lot}/serials` | `SerialSupplement` | `LotSerials & {created_serials:string[]}` |
| GET | `/api/mes/v1/warehouse/lots/{lot}/serial-labels` | `{serials?:S(100)[]}` | `application/pdf` · 80 × 60 mm labels |

```text
SerialPool = {available_registered:Count,outstanding_binding:number,free_serials:Count,serial_deficit:Count}
LotSerials = SerialPool & {lot_id:Id,lot_number:string,status:LotStatus,material_id:Id,material_code:string,
             material_name:string,quantity_received:Qty,quantity_available:Qty,registered_count:Count,
             supplementable_count:Count,pool:SerialPool,serials:RegisteredSerial[]}
RegisteredSerial = {id:Id,serial_no:string,status:string,available:boolean,created_at:Time|null,
                    registered_at_station:boolean,auto_generated:boolean,external_source:string|null,delivery_note_no:string|null}
SerialSupplement = ({serials:S(100)[]} | {auto_generate_count:Count}) &
                   {external_source?:S(100)|null,delivery_note_no?:S(100)|null}
```

An Admin, Warehouse Manager or user with `receiving.receive` can supplement a serial-tracked lot. Submit 1–500 distinct SNs or one generation count in that range, within `supplementable_count`. Labels accept an optional selection of 1–500 registered SNs from this lot. Registration changes the serial pool without increasing stock. `serial_deficit` is the positive gap between the rounded-up outstanding binding quantity and available registered SNs. Inventory shows this gap separately from free SNs.

In reconciliation, a recorded ERP acknowledgement (`erp_synced_at` or `erp_status:"acknowledged"`) takes priority and displays `ERP 已自动同步`. A manual voucher displays `人工已记凭证` while ERP acknowledgement remains outstanding. Rows with neither display `待 ERP 回执`.

### ERP preparation and warehouse handoff

发料单内的三个 `erp-dispatches` 接口均要求 `receiving.receive`、同租户和可见工单。只读源限定的租户不一致时返回 403。候选查询依次使用发料专用地址、本地只读文件、统一快照中的 `material_dispatches`。未配置时返回 200、`configured=false` 和空候选。支持按单号、任务号、项目号、物料、批次及外部凭据搜索，保留命中组的完整未认领明细。分组优先取 ERP 单号、任务号、流水号、外部凭据。客户端原样回传 `group_key`。

仅在首次查询中唯一精确匹配、没有推荐组且整组可导入时返回自动同步键。无任务号的推荐须人工预览。已绑定其他工单的任务标记为其他未认领，禁止再次绑定。同步每次接收 1 至 200 个不同凭据。服务端重新读取只读源，锁定工单和当前发料单，复核物料、版本、单位、净待发量、批次与 BOM 额度。数量和批次由只读源提供。免签行自动签收，其他行等待产线签收。已发完或紧急补发单仅允许 `reconcile` 且须有发料记录。关联凭证不重复发料。返回发料单详情、本次 `sync_batch`、`sync_batch_id`、缺 SN 批次和汇总 `{lot_count,total_missing}`。

关联模式仅可选择有已过账、未同步且未关联独立 ERP 凭证的出库单据的物料行。没有可关联单据时返回 422，不占用认领键。关联或回退后如仍有待同步的出入库单据，发料单保持 `erp_sync_status="pending"`、`erp_synced_at=null`。全部单据同步后才标记为 `posted`。

详情与预览返回最近 20 个同步批次，含全局导入及已回退记录。`can_rollback` 仅供预览。提交回退时重新加锁校验，遇到已关闭或取消、退料、差异补签或核销、整机投用、零件 SN 占用、坏件或线边余额不足时返回 422。耗材还须满足本工单在该线边仓余额下的净余量足以冲销本批签收量。全局导入将同一凭据拆到多张发料单时，`voucher_nos` 列出同工单内须一起冲销的发料单。回退冲销已签收线边流水及源端已入账的出库单，清理未使用的随单 SN 与行引用，恢复凭证状态，释放本租户的凭据认领和无其他引用的新增任务绑定。本次同步写入的物料批次版本仅在无其他引用时清除。凭证关联回退只还原仍保留本次标记的单据。同步与回退保留审计记录，全程不向 ERP 写回。

`GET /api/mes/v1/warehouse/vouchers/{voucher}/prep-list` and `GET /api/mes/v1/warehouse/vouchers/{voucher}/prep-list/export` share the same tenant and order scope. They accept any of `tab:warehouse`, `warehouse.issue`, `receiving.receive`, `create work orders`, `edit work orders`, `execution.material_sign`. Cancelled vouchers return 409. Both default to `mode=summary`. Export defaults to `format=xlsx` and returns a file directly. Neither endpoint posts stock.

```text
PrepList = {voucher:{id:Id,voucher_no:string,status:VoucherStatus,priority:string,requested_at:Time|null},
            work_order:{id:Id,order_no:string,planned_qty:Count,erp_project_no:string|null,erp_job_nos:string[]},
            mode:"summary"|"by_job"|"by_workstation",split_applied:boolean,split_notice:string|null,
            summary:{total_items:Count,total_requested:Qty,total_issued:Qty,total_pending_issue:Qty},
            items:PrepItem[],groups?:PrepGroup[]}
PrepGroup = {step_no:Id|null,step_name:string|null,step_stage:"offline"|"online"|null,
             workstation_label:string,workstations:CodeRef[],items:WorkstationPrepItem[]}
WorkstationPrepItem = PrepItem & {line_id:Id,line_no:Id,step_no:Id|null,issue_step_no:Id|null,
                                  delivery_step_no:Id|null,install_step_name:string|null,step_name:string|null,
                                  workstation_label:string,requires_line_sign:boolean,per_unit_qty:Qty|null}
PrepItem = {material_id:Id,material_code:string,material_name:string,material_revision:string|null,uom:string|null,
            supply_mode:string,is_consumable:boolean,step_nos:Id[],issue_step_nos?:Id[],qty_requested:Qty,qty_issued:Qty,qty_received:Qty,
            qty_pending_issue:Qty,warehouse_available_qty:Qty,erp_job_no?:string,per_job_qty?:Qty,
            suggested_lots:{lot_number:string,warehouse_code:string,bin_code:string|null,quantity_available:Qty}[]}
```

Aggregate across steps by material identity, revision, unit, supply mode and consumable flag. Pending quantity is `max(0, requested − issued)`. Inventory and suggested lots are advisory. In `by_job` mode, each item gains `erp_job_no` and `per_job_qty` only if the positive job count equals planned units and every requested quantity divides exactly at three decimal places. Otherwise return summary rows with `split_applied=false` and a `split_notice`. Totals always count the original groups. Only the requested amount is apportioned in the export. Never sum repeated issued, pending or available quantities across jobs.

For XLSX and CSV exports with `mode=by_job` and `split_applied=true`, the quantity headers are `每任务应备数`, `整单已发数量` and `整单待备数量`. Summary and fallback rows use `应备总数`, `已发数量` and `待备数量`, with job numbers joined by `、` in `ERP任务号`. In both modes, `供料属性` displays `主材扫码绑定` for `factory_bind`, `工厂领料辅料` for `factory_consumable`, `供应商随件` for `supplier_provided` and `—` for unknown values.

`GET /api/mes/v1/warehouse/vouchers/{voucher}/prep-list?mode=by_workstation` preserves individual voucher lines in step and workstation groups. Each group shows its destination, stage, single-unit demand, signing policy and suggested lots with locations. The flat `items` array contains the same rows in group order. Count each row once. This mode returns `split_applied=false` and `split_notice=null`. Download the same rows using `GET /api/mes/v1/warehouse/vouchers/{voucher}/prep-list/export?format=xlsx&mode=by_workstation` or substitute `format=csv`. The printed sheet includes a handoff signature area per group.

#### Scheduled read-only ERP sync

MES reads ERP feeds over HTTP `GET` only. A manual `POST` goes to MES to start the same read-only import as the scheduler. The sync writes local MES records and run history only. It never sends changes, acknowledgments or other writes back to ERP. Clients submit a scope and obtain feed configuration status from MES. They never supply a feed URL.

The warehouse reconciliation response includes all seven sources and up to ten runs, newest first. Admin and Warehouse Manager can trigger a run. A user with only `receiving.receive` can view reconciliation but cannot start a run. Omit `source` for `all`. The server normalizes `stock` to `inventory`. An invalid scope returns 422. A trigger during a manual or scheduled run returns `409 STATE_CONFLICT`, but retrying after the run finishes is safe because each domain importer replays records idempotently. Read `status` on the returned run to distinguish `partial` or `failed` from `succeeded`. Load the selected run by ID to inspect counts and up to 50 sanitized error samples with one-based row numbers. Refresh reconciliation after a manual run.

A unified JSON feed can carry multiple sections. Split feeds for the four warehouse domains use the corresponding sections below. MES requests each distinct feed once and prefers the dedicated feed for a single warehouse domain. Each section is an array of records. Include `snapshot_at` for purchase, BOM and sales snapshots. Feeds with warehouse operations alone can omit it and use the time of import. Purchase, BOM and sales snapshots commit together. Warehouse operations report results per row.

| Domain | JSON sections | Meaning |
| --- | --- | --- |
| `inventory` | `material_lots`, `stock_balances` | Lots identify `material_code` and `lot_number` with `quantity_available`. Optional `location_code` identifies the bin in the resolved warehouse. Balances give the warehouse quantity for a material or product. |
| `receiving` | `inbound_receipts` | Each receipt gives `erp_receipt_no`, `material_code`, `lot_number` and positive `quantity`. Optional `warehouse_code` and `location_code` identify the destination. |
| `material_dispatch` | `material_dispatches` | Match the work order or ERP job and import the issue by `external_reference` with material, lot and quantity. |
| `finished_outbound` | `finished_outbounds` | Match `erp_outbound_no` to a local shipment or posted issue using `shipment_no`, `stock_document_no`, `sales_order_no` or `serials`. |
| `purchase` | `lines`, `delivery_lines`, `locations`, `posted_receipts` | Purchase order lines, deliveries, receiving locations and receipt acknowledgments. A split receiving feed can also carry these sections. |
| `bom` | `boms` | Released bills of materials. |
| `sales` | `sales` | Sales order lines. |

#### ERP dispatch import

`POST /api/v1/erp/material-dispatches/import` is a tenant-scoped integration endpoint with `erp:stock:write`. Send 1–200 rows in `dispatches`. Each row requires `external_reference`, `material_code`, `lot_number`, positive `quantity` with at most three decimal places, and at least one of `work_order_no` or `erp_job_no`. Send consistent identifiers when supplying both. Optional fields include `erp_project_no`, `erp_transaction_id`, `erp_voucher_no`, `material_revision`, `supplier_lot_no`, `warehouse_code`, `unit_of_measure`, `issued_at` and `notes`. Specify the revision when several match. See the [operator guide and sample request](erp-warehouse-handoff-guide.md).

Request validation failures return 422. Valid requests process rows in separate transactions and return `{data:{imported,skipped,errors,results}}` with HTTP 200 or 207 when any row fails. Inspect each result by one-based `row` and `external_reference`. Reuse the same external reference for retries on the same order. Matching material, lot and quantity replay as `skipped` with the existing transfer IDs. Conflicting values produce a row error.

When the service cannot match a unique work order, both `data.errors` and `data.results` include `{"error_code":"UNMATCHED_WORK_ORDER","work_order_id":null}` alongside `row`, `external_reference` and `message`. The corresponding result also has `"status":"error"`. Check the order number and ERP job binding before retrying that row.

For accepted issues the service checks frozen BOM capacity and lot eligibility, allocates across matching voucher lines and posts stock document lines with `booked_at_source = true`. ERP has already booked the movement, so MES records custody without a second inventory deduction. The transaction sets `erp_synced_at` before commit to exclude the documents from pending ERP export. Transfers carry `issued_source = 'erp'`, `issued_by = null`, `erp_job_no`, `erp_project_no` and `erp_transaction_id`. Unsigned batches enter the fixed station's `GET /station-terminal/material-sign/queue`. The signer uses `POST /station-terminal/material-sign/scan` with `quick` or `verify` mode. Resolve ambiguous lots by transfer ID. A short receipt requires a discrepancy reason.

### 虚拟线边仓与一键余料统计

虚拟线边仓支持按「全车间共用（`scope:"workshop"`）」或「指定一条/多条产线共用（`scope:"lines"`）」共享同一本虚拟台账。线边记账、盘点和核销只改变虚拟余额，不修改实体仓及其库存，也不生成或回写 ERP 凭证。原业务单据仍按各自流程处理。没有关联产线的业务跳过线边记账。

仅个人账号可访问。所有请求都受租户限制，除 `Admin`、`Supervisor` 外，账号只能访问其 `actor->lines()` 所覆盖的线边仓（或明确归属其授权产线的共用仓），越界返回 404；创建或切换到全车间共用仓须对本租户全部活跃产线具备管理权限，否则返回 403。执行下表中的操作须具备对应行所列权限中的至少一项。

| 操作 | 所需权限 |
| --- | --- |
| 查看、查询和导出 | `execution.operate`、`execution.material_sign`、`execution.supervise`、`view work orders`、`create work orders`、`edit work orders`、`manage system settings` |
| 登记手工流水、创建盘点单、录入实盘数和取消盘点（`can_record`） | `execution.material_sign`、`execution.supervise`、`manage system settings` |
| 创建线边仓、修改仓库与产线归属配置、设置高值标记和确认盘点（`can_manage`） | `execution.supervise`、`manage system settings` |

下表列出 `ExecutionJson::success` 的 `data` 或直接下载的文件。除三项新建操作返回 201 外，成功均返回 200。分页接口接受 `page` 和 `per_page`，从第 1 页开始，每页默认 50 条、最多 100 条。`Page<T>` 在 `data` 中返回数组，顶层同时返回 `meta: {page,per_page,total,last_page}`。

| 方法 | 路径 | 查询参数或请求体 | 成功响应 |
| --- | --- | --- | --- |
| GET | `/api/mes/v1/lineside/warehouses` | — | `{warehouses:LinesideWarehouse[],lines:LinesideLine[],can_manage,can_record}` |
| POST | `/api/mes/v1/lineside/warehouses` | `{code?,name,scope:"workshop"\|"lines",line_ids?:Id[],detach_other_lines?:boolean,high_value_threshold?,is_active?,notes?}` | 201，`LinesideWarehouse` |
| PATCH | `/api/mes/v1/lineside/warehouses/{warehouse}` | `{name?,scope?,line_ids?:Id[],detach_other_lines?:boolean,high_value_threshold?,is_active?,notes?}` | `LinesideWarehouse` |
| GET | `/api/mes/v1/lineside/balances` | `BalanceFilter` | `Page<LinesideBalance>` |
| PATCH | `/api/mes/v1/lineside/balances/{balance}/high-value` | `{is_high_value_override:true\|false\|null}` | 更新高值标记 |
| GET | `/api/mes/v1/lineside/summary` | `BalanceFilter` | `LinesideSummary` |
| GET | `/api/mes/v1/lineside/summary/export` | `BalanceFilter & {format:"xlsx"\|"csv"}` | XLSX 工作簿或 CSV 汇总文件 |
| GET | `/api/mes/v1/lineside/movements` | `WarehouseTarget & {movement_type?,project_ref?}` | `Page<LinesideMovement>` |
| POST | `/api/mes/v1/lineside/movements` | `ManualMovement` | 201，`LinesideMovement` |
| GET | `/api/mes/v1/lineside/stocktakes` | `WarehouseTarget & {status?}` | `Page<StocktakeHeader>` |
| POST | `/api/mes/v1/lineside/stocktakes` | `WarehouseTarget & {scope,balance_ids?:Id[],project_ref?,notes?,request_id:S(100)}` | 201，`StocktakeDetail` |
| GET | `/api/mes/v1/lineside/stocktakes/{stocktake}` | — | `StocktakeDetail` |
| POST | `/api/mes/v1/lineside/stocktakes/{stocktake}/counts` | `{count_version?,lines:[{id,counted_qty,disposition?,notes?}]}` | `StocktakeDetail` |
| POST | `/api/mes/v1/lineside/stocktakes/{stocktake}/confirm` | `{count_version?}` | `StocktakeDetail` |
| POST | `/api/mes/v1/lineside/stocktakes/{stocktake}/cancel` | `{reason}` | `StocktakeDetail` |

新建手工流水和盘点单分别在请求体中提交 `idempotency_key` 和 `request_id`，均为最长 100 个字符的非空字符串，无需另传 `operation`。同一次提交失败后重试须保留原键和参数。同键同参数重放仍返回 201，不重复记账或建单。同键不同参数返回 409。

#### 仓库、余额与导出

```text
WarehouseTarget = {lineside_warehouse_id:Id,line_id?:Id} | {line_id:Id,lineside_warehouse_id?:Id}
LinesideLine = {id:Id,code:string,name:string,lineside_warehouse_id:Id|null}
LinesideWarehouse = {id:Id,scope:"workshop"|"lines",line_id:Id|null,line_name:string,line_ids:Id[],
                     lines:{id:Id,code:string,name:string}[],code:string,name:string,
                     high_value_threshold,is_active,notes,has_history:boolean,covered_line_count?:Count}
BalanceFilter = WarehouseTarget & {q?,category?,project_ref?,high_value?}
LinesideBalance = {id,material_id,material_code,material_name,material_revision,category,uom,on_hand_qty,
                   total_received_qty,total_consumed_qty,total_returned_qty,total_adjusted_qty,
                   last_project_ref,last_movement_at,is_high_value,is_high_value_override,unit_price}
LinesideSummary = {balances:LinesideBalance[],
                   preassemblies:[{batch_code,part_code,psn,order_no,status,recorded_at}],
                   kpis:{balance_count,high_value_count,negative_count,preassembly_count}}
```

- 未创建全车间共用仓前，查询仓库时按需为尚未显式绑定的可见活跃产线初始化单线仓，高值阈值默认为 500。存在全车间共用仓时（每个组织最多 1 个），未显式绑定到指定产线仓的新增或现有产线自动解析到该全车间共用仓。停用后禁止新增手工流水和新建盘点单，自动记账继续执行。
- 切换为全车间共用或迁移产线时，若传入 `detach_other_lines:true`（或迁移走某旧仓全部产线），没有任何余额、流水和盘点单的空旧仓会自动软删除；已有历史记录的旧仓会保留为历史台账（`line_id:null,line_ids:[]`）供继续查询或清账。
- 余额、汇总、流水、盘点和导出支持传 `lineside_warehouse_id` 或 `line_id`（向后兼容）；若同时传入且所选产线不属于该线边仓，返回 422。`q` 搜索物料编码或名称。`category` 可选辅料（`consumable`）、半成品（`semi_finished`）或主料（`main_material`）。`high_value` 传 `1` 筛选高值物料，传 `0` 筛选其余物料。`is_high_value_override` 传 `true` 或 `false` 可手工指定高值与否，传 `null` 恢复按阈值自动判断。
- `project_ref` 精确匹配曾有该项目流水的余额行。即使最近一笔属于其他项目，该行仍会入选，显示当前线边仓的共用余额。在库预装件单独列示和计数，不计入物料余额。
- XLSX 包含“余料统计汇总”“在库预装半成品明细”“项目收尾盘点表”三张工作表。CSV 仅含汇总，采用带 BOM 的 UTF-8 编码。两种格式均防止公式注入，并返回 `Cache-Control: private, no-store`。

#### 手工流水与自动记账

```text
ManualMovement = WarehouseTarget & {material_code?,material_id?,category,material_revision?,movement_type,
                                    quantity,reason,project_ref?,idempotency_key:S(100)}
LinesideMovement = {id,material_code,material_name,category,material_revision,uom,movement_type,
                    quantity_delta,balance_after,reference,project_ref,reason,occurred_at,
                    performed_by,work_order_id,serial_unit_id,line_id,line_code,line_name}
```

手工登记须提供 `material_code` 或 `material_id`，并填写原因 `reason`。`quantity` 为正数，最多四位小数。仅允许期初入账（`opening_balance`）、手工耗用（`manual_consume`）和报废核销（`scrap_writeoff`）。后两项扣减不得超过现存量。流水以 `quantity_delta` 表示带正负号的变动量，以 `balance_after` 表示变动后余额。

| 自动流水类型 | 记账时点和数量变化 |
| --- | --- |
| `receive_transfer` | 首次签收按实收量入账。免签发料和 ERP 免签发料直接入账。 |
| `receive_supplement` | 签收差异仅在补签时增加补签量，核销差异不入账。 |
| `return_to_warehouse` | 退料时扣减线边余额。 |
| `consumable_backflush` | 工序首次完工时倒冲辅料，允许出现负余额。返工完工不重复扣减。 |
| `component_bind` | 绑定受控部件时扣减用量。 |
| `bind_restore` | 拆卸时仅在恢复绑定额度的情况下加回用量，拆下坏件不加回。 |
| `stocktake_adjust` | 确认盘点时按差异调平余额。 |

#### 盘点与项目收尾

```text
StocktakeHeader = {id,stocktake_no,status,scope,project_ref,notes,created_at,cancel_reason,count_version}
StocktakeDetail = StocktakeHeader & {lines:[{id,balance_id,material_code,material_name,material_revision,
                   category,uom,is_high_value,unit_price,book_qty,book_qty_at_confirm,counted_qty,
                   variance_qty,disposition,notes}]}
```

1. 建单时用 `scope` 选择全部（`full`）、高值（`high_value`）、辅料（`consumable`）、半成品（`semi_finished`）或指定余额行（`selected`）。指定余额行时必传 `balance_ids`。范围内没有可盘点的余额行时返回 422。列表只含单头，详情和写入响应均含明细。
2. 仅草稿（`draft`）可录数、确认或取消。可分批提交明细，`lines[].id` 必须使用盘点行 ID，不能用 `balance_id` 代替。`counted_qty` 为非负数，最多四位小数。每行可选结转（`carry_forward`）、建议退料（`suggest_return`）或报废核销（`scrap_writeoff`）。
3. 页面录入和确认时回传 `count_version`，每次保存递增。若版本过期，返回 409，需重新打开核对处置方式。全部录数后才能确认。若建单后发生新流水，即使余额恢复原值，确认也返回 409，需重新盘点。确认成功后状态为 `confirmed`，先将各行余额调至实盘量，再将报废核销行的实盘量全额扣至零。建议退料仅记录建议，不自动办理退料。
4. 取消时必填 `reason`，取消后状态为 `cancelled`。对已确认单重复确认，或对已取消单以相同原因再次取消，均可安全重放。

## Execution and fixed terminal

### Traveler and preassembly

| Method | Path relative to `/api/mes/v1` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/orders/{workOrder}/traveler` | `{unit_id?:Id,step?:Id,station_id?:Id,tab?:TravelerTab}` · `step` requires `unit_id` | `Traveler` |
| GET | `/execution/preassembly/semi-finished` | `{page?:Id,per_page?:Id,q?:S(128),pending_page?:Id,stocked_page?:Id}` | `SemiFinishedLedger` |
| POST | `/execution/units/{serialUnit}/semi-finished-store` | `{location_code:S(128)}` · optional `Idempotency-Key` UUID | `SemiFinishedReceipt` |
| GET | `/execution/station-exceptions` | `List & {status?:"open"\|"resolved",category?:ExceptionCategory,line_id?:Id,workstation_id?:Id,work_order_id?:Id,serial_unit_id?:Id}` | `Page<StationException>` |
| GET | `/orders/{id}/traveler/reference` | — | `image/png` |
| POST | `/orders/{workOrder}/units/batch-launch` | `{quantity:Count,station_id?:Id\|null,serials?:S(128)[],request_key?:UUID\|null}` · optional `Idempotency-Key` UUID | `BatchLaunch` · 201 |
| GET | `/orders/{workOrder}/labels/{format}` | `format=pdf\|zpl`, `{unit_ids?:string,scope?:"all"\|"unconfirmed"}` | `application/pdf` inline or `application/zpl` attachment |
| POST | `/orders/{workOrder}/preparations` | `{release_id:Id,action_id:S(48),station_id:Id}` | `{preparations:Preparation[]}` |
| POST | `/orders/execution/start` | `TravelerFocus & {serial:S(128),time_mode:"scan"}` | `{unit:Unit,result:unknown}` |
| POST | `/orders/execution/bind` | `TravelerFocus & {lot:S(128),quantity:Qty+,substitute_approval_id?:Id}` with `Idempotency-Key` UUID | `{unit:Unit,result:object}` |
| POST | `/orders/execution/remove` | `{unit_id:Id,station_id:Id,release?:Id,step?:Id,component_id:Id,reason:S(1500),restore_quota?:boolean}` | `{unit:Unit,result:object}` |
| POST | `/orders/units/{serialUnit}/bind-final-sn` | `TravelerFocus & {action_id?:KeyId,psn?:S(128),code:S(128),rescan?:S(128)}` | `{unit:Unit,old_psn:string,serial_no:string,pending_rescan:boolean}` |
| POST | `/orders/units/{serialUnit}/label-cancel` | `{kind:"cancel_bind_final_sn",station_id:Id,step:Id,cycle:Id,release:Id}` | `Unit` · Cancels the pending final SN binding at the current station. |
| GET | `/orders/units/{serialUnit}/packaging` | `{station_id?:Id}` | `UnitPackagingState` |
| POST | `/orders/units/{serialUnit}/packaging/cartons` | `{station_id?:Id,code?:string,pallet_id?:Id}` | `{container:Container} & UnitPackagingState` · 201 |
| POST | `/orders/units/{serialUnit}/packaging/pallets` | `{station_id?:Id,code?:string}` | `{container:Container} & UnitPackagingState` · 201 |
| POST | `/orders/units/{serialUnit}/packaging/pack` | `{station_id?:Id,carton_id?:Id,pallet_id?:Id}` | `UnitPackagingState` |
| POST | `/orders/units/{serialUnit}/packaging/unpack` | `{reason:S(1500),station_id?:Id}` | `UnitPackagingState` |
| POST | `/orders/units/{serialUnit}/packaging/cartons/{carton}/discard` | `{station_id?:Id}` | `UnitPackagingState` |
| POST | `/orders/units/{serialUnit}/packaging/cartons/{carton}/pallet` | `{station_id?:Id,pallet_id:Id}` | `UnitPackagingState` |
| POST | `/orders/units/{serialUnit}/packaging/cartons/{carton}/close` | `{station_id?:Id}` | `UnitPackagingState` |
| POST | `/orders/units/{serialUnit}/packaging/pallets/{pallet}/close` | `{station_id?:Id}` | `UnitPackagingState` |
| GET | `/preassembly/batches` | `List & {status?:PreassemblyState,revision_id?:Id}` | `Page<PreassemblyBatch>` |
| GET | `/preassembly/batches/{id}` | — | `PreassemblyBatch & {parts:PreassemblyPart[],reservations:PreassemblyReservation[]}` |
| GET | `/preassembly/catalog` | `{target_order?:Id}` | `{options:{option:Sha256,revision_id:Id,station_id:Id,item:string,revision:string}[],locations:Bin[],demands:PreassemblyDemand[]}` |
| POST | `/preassembly/batches` | `{request_id:UUID,quantity:Id,location:Id} & (PreassemblyTarget\|{option:Sha256})` | `PreassemblyBatch` · 201 on creation, 200 on replay |
| POST | `/preassembly/batches/{id}/receive` | `Key`, `{serial:S(100)}` | `{batch:PreassemblyBatch,part:PreassemblyPart}` |
| POST | `/preassembly/batches/{id}/inspect` | `Key`, `{passed:boolean,note:S(1500)}` | `PreassemblyBatch` |
| POST | `/preassembly/allocations` | `{batch:Id,request_id:UUID,quantity:Id,reason:S(1500),from?:Id} & (PreassemblyTarget\|{from:Id})` | `{batch:PreassemblyBatch,reservations:PreassemblyReservation[]}` |
| POST | `/preassembly/bindings/{id}/detach` | `Key`, `{serial:S(100),code:S(32),station:Id,reason:S(1000)}` | `{binding_id:Id,detached_at:Time,part:PreassemblyPart}` |
| POST | `/preassembly/bindings/{id}/disposition/signature` | `PreassemblyDisposition` | `Challenge` |
| POST | `/preassembly/bindings/{id}/disposition` | `PreassemblyDisposition & Credential` | `{binding_id:Id,recovery_id:Id,decision:"recover"\|"quarantine",decided_at:Time}` |
| GET | `/preassembly/labels/{code}` | — | `image/svg+xml` |

```text
TravelerTab = "steps"|"materials"|"inspection"|"tests"|"rework"|"packing"
UnitStatus = "in_production"|"completed"|"scrapped"|"shipped"|"blocked"
Unit = {id:Id,order_id:Id,psn:string|null,sn:string|null,status:UnitStatus}
TravelerUnit = Unit & {label_confirmed:boolean|null,open_shortages_count:Count,open_shortages:Shortage[]}
SelectedTravelerUnit = TravelerUnit & {can_store_semi_finished:boolean,semi_finished_stock:SemiFinishedReceipt|null,
                                       semi_finished_stock_reason:string|null}
SemiFinishedLocation = CodeRef & {warehouse_id:Id,warehouse_code:string,warehouse_name:string}
SemiFinishedReceipt = {id:Id,warehouse:CodeRef,received_at:Time,document:{id:Id,document_no:string,status:string},lot:{id:Id,lot_number:string},
                       location:CodeRef,material:CodeRef,unit:{id:Id,serial_no:string,status:UnitStatus,work_order_id:Id}}
LedgerPage = {page:Id,per_page:Id,total:Count,last_page:Id}
LedgerUnit = {id:Id,serial_no:string|null,work_order_id:Id,order_no:string}
SemiFinishedRow = LedgerUnit & {psn:string|null,material:CodeRef|null,completed_at:Time}
SemiFinishedLedger = {summary:{pending:Count,stocked:Count,installed:Count},can_store:boolean,
                      locations:(SemiFinishedLocation & {warehouse_is_default:boolean})[],
                      pagination:{pending:LedgerPage,stocked:LedgerPage},
                      pending_units:(SemiFinishedRow & {lifecycle_status:"pending",can_store:boolean,reason:string|null})[],
                      stocked_units:(SemiFinishedRow & {lifecycle_status:"stocked"|"installed",received_at:Time,
                        document:{id:Id,document_no:string},lot:{id:Id,lot_number:string},warehouse:CodeRef,location:CodeRef,parent:LedgerUnit|null})[]}
BatchLaunch = {order_id:Id,count:Count,units:Unit[],unit_ids:Id[],launch_capacity:Count,
               label_pdf_url:URL,label_zpl_url:URL}
Preparation = {id:S(48),name:string,text:string,step:FrozenStep,current:boolean,
               person:string|null,workstation:string|null,performed_at:Time|null}
Traveler = {order:Order & {is_preassembly_branch:boolean},unit:SelectedTravelerUnit|null,tab:TravelerTab,route:FrozenRoute,reference_url:URL|null,
            semi_finished_locations:SemiFinishedLocation[],
            open_shortages_units:Count,open_shortages_count:Count,open_shortages:Shortage[],
            units:TravelerUnit[],launch_capacity:Count,requires_label:boolean,preparations:Preparation[],
            can_batch_launch:boolean,can_print_labels:boolean,has_label_template:boolean,
            steps:StepProgress[],workstations:CodeRef[],materials:TravelerMaterial[],inspections:TravelerInspection[],
            ipqc_records:SpotCheck[],bad_part_cases:BadPartCase[],station_exceptions:StationException[],
            tests:TestRun[],test_reports:TravelerTestGroup[],quality_disposition_offers:RetestOffer[],
            graph:{nodes:FrozenStep[],edges:RouteEdge[]},reworks:Rework[],packing:PackingList|null,holds:HoldRecord[]}
TravelerInspection = InspectionCycle & {step:Id,sheets:object[],gate:object,previous_cycles:InspectionCycle[]}
InspectionCycle = {cycle:Id,items:InspectionResult[],ipqc_items:InspectionResult[],evidences:object[],signatures:object[]}
InspectionResult = {action_id:KeyId,item_id:KeyId,numeric_value:string|null,text_value:string|null,
                    verdict:"pending"|"ok"|"ng",recorded_by_name:string|null,note:string|null}
SpotCheck = {id:Id,step_no:Id,cycle:Id,passed:boolean,observations:string,inspector_id:Id,
             inspector_name:string|null,created_at:Time}
TravelerMaterial = {id:Id,identifier:string,material:CodeRef|null,unbound_at:Time|null,
                    removal_station_id:Id|null,recovery:Recovery|null}
TravelerTestGroup = {step:Id,reports:{id:Id,failure_hold_id:Id|null,reviewed_at:Time|null}[]}
TravelerFocus = {unit_id:Id,station_id:Id,step:Id,cycle:Id,release:Id}
StepProgress = {number:Id,cycle:Id,release:Id,station_id:Id|null,station_choices:Id[],
                timed:boolean,needs_resume:boolean,time_run_state:"paused"|"handoff"|"interrupted"|"active"|null,
                state:"waiting"|"ready"|"active"|"completed"|"held",blockers:string[],actions:ActionProgress[]}
PreassemblyState = "open"|"inspection"|"released"|"rejected"
PreassemblyBatch = {id:Id,code:string,work_order_id:Id,revision_id:Id,item:string,revision:string,location:Id,
                    status:PreassemblyState,quantity:Count,received:Count,available:Count}
PreassemblyPart = {id:Id,code:string,source_unit:Unit,recorded_at:Time,bound_at:Time|null,detached_at:Time|null,label_url:URL}
PreassemblyDisposition = {unit_id:Id,code:S(32),decision:"recover"|"quarantine",reason:S(1000)}
PreassemblyTarget = {target_order:Id,release:Id,step:Id,feeder:S(48)}
PreassemblyDemand = PreassemblyTarget & {revision_id:Id,station_id:Id,quantity:Count,requires_quality:boolean}
PreassemblyReservation = PreassemblyTarget & {id:Id,batch_id:Id,quantity:Count}
```

An explicit unit outside the selected order returns 404. Use the selected unit's pinned release for route, BOM and cycle. Without a unit the traveler is order-scoped. `tab` defaults to `steps`. A traveler unit's `label_confirmed` is `null` if it has no initial label record.

`GET /api/mes/v1/orders/{workOrder}/traveler` returns `station_exceptions` for the selected unit, including resolved records, newest first. With no selected unit this field is `[]`. The [execution route table](../backend/routes/mes-api-execution.php) registers this path only. It has no alias at `GET /api/mes/v1/execution/work-orders/{workOrder}/traveler`.

`GET /api/mes/v1/execution/station-exceptions` lists station and unit records for the current tenant. It requires one of `view work orders`, `execution.operate`, `execution.quality`, `execution.supervise` or `execution.fqc`. Readers outside the Admin and Supervisor roles see only assigned lines. Open records sort first, then newest start time and highest ID.

For FQC, open `GET /api/mes/v1/orders/{workOrder}/traveler?unit_id={unitId}`. Match self and IPQC results to sheet definitions by `action_id` and `item_id`. Both current and previous cycles include `recorded_by_name` for each result, `signer_name` on signatures and authorized photo URLs. Exclude invalidated photos and signatures from current totals. Group the unit's `ipqc_records` by `step_no`, including spot checks on steps without a sheet.

Each `materials.*.recovery` is the recovery record for that component binding or `null` before recovery starts. On a scrapped unit, only an installed binding with no recovery can start approval. Use `approved_at`, `removed_at` and `decided_at` to distinguish pending removal, pending inspection and a final decision.

An independent quality signer with `execution.quality` scans the detached stock preassembly code and requests a disposition challenge for the original unit and binding. Submit the same decision and reason with the credential. `recover` releases the part for a fresh scan on the original unit, step and feeder without consuming another reservation. `quarantine` rejects reuse and allows a replacement. Both decisions preserve the removal record and signature.

A step with `needs_resume:true` accepts a fresh physical scan through `start`. Use the same binding receipt key when retrying identical input. Before step completion, `restore_quota:true` or the terminal action `unbind_mistake` restores signed lot availability and line-side stock for a mistaken batch or lot-issued part SN scan. The part SN must be completed and free of holds. The terminal exposes `installed_components[].can_undo_mistake` and excludes bindings linked to bad parts or credited to non-cancelled shortages. Ordinary component removal retains consumption. A sealed carton without a pallet can still join an open pallet. Only empty open cartons can be discarded.

Submit `code` and the scanned PSN without `rescan` first. When the route requires a second scan, the server returns `pending_rescan:true` and stores `pending_final_sn` in the current, non-invalidated pass's `production_record`. Submit that reserved value as `code` and the physical scan as `rescan` to confirm. The existing operator command `POST /operator/execution/process-inspection/{unit}` accepts `{kind:"cancel_bind_final_sn",step,cycle,release,station_id}` to release the reservation.

Batch generation and printing require production operation, supervision, or work-order planning permission and access to the order's tenant and line. Generate 1–500 units atomically within `launch_capacity`. Supply a list containing exactly `quantity` unique normalized identifiers or use the configured sequence. Label-first routes issue final SNs. Other routes issue process codes. The initial label binds to the supplied candidate station, or to the eligible station that first scan-confirms it. Retry the same request with the same UUID to recover the original 201 response. Batch generation can proceed while materials are being issued. Shop-floor confirmation and start enforce the frozen route's material and preparation gates.

Label downloads accept a comma-separated list of unit IDs from the order. Without an explicit list, `all` selects non-terminal units and `unconfirmed` selects those with an initial label awaiting confirmation. Unknown or out-of-order IDs return 404. An explicit list containing completed, shipped, or scrapped units returns 422. Each download accepts up to 200 labels and uses the tenant's default serial-unit template with barcode or QR. Successful downloads use `Cache-Control: private, no-store`. The generated download URLs target the units created by that request. Split larger selections into groups of at most 200.

Complete preparations in locked route order at the supplied qualified station. Use the order's current `release_id` and the preparation's `id` as `action_id`. The response returns the current preparation checklist. [Execution traveler API](../backend/app/Http/Controllers/Api/Mes/Execution/OrderTravelerController.php)

The default `semi_finished` tab on `/mes/preassembly` lists units from independent orders visible to the current tenant and user. Reading requires preassembly planning access, `execution.operate` or `execution.quality`. Search by SN, PSN, work order, material or lot with `q`. Each list has its own page number, defaulting to `page`. Pending rows include blocked units with a reason. The ledger includes installed units. `summary.stocked` counts received SNs with no active parent, including issued units awaiting installation. Use the lot balance for available stock. Parent details require access to the parent order.

Putaway requires `execution.operate` or `receiving.receive` and access to the source order. The frozen route must end in `semi_finished`. Complete all steps and `factory_bind` installations, assign the permanent SN, and resolve open shortages, bad parts, holds and rework. The order tracks `factory_consumable` lots through signed issues. A nonempty `fqc` checklist requires final sign-off. An empty checklist permits immediate putaway after completion. Routes with a packaging step require a checklist and a sealed package before that step can finish. The output must be an active serial-tracked manufactured material. The order's template identifies it first, with a unique match by product as fallback. The `PA-B-*` branch orders retain their existing preassembly receipt flow.

Scan an active non-quarantine bin in an active `semi_finished` warehouse in the same tenant. The ledger and traveler list these bins with the default warehouse first, then bin code and ID. The traveler returns an empty list for other routes. The bin determines the warehouse. Each SN posts one material receipt (`MR`) for one unit. The `SF-*` lot groups units with the same order, production revision, material and bin. A retry for that SN and bin returns the receipt. A new request for a different bin returns 422. Reversal requires sufficient available lot stock and free serials. The SN must still belong to the received lot, be free of quarantine and have no installation history. Reversal removes the stock link and returns the unit to production. A blocked unit remains blocked until its hold is cleared. Replaying a reversed receipt with its old request key returns 404.

Both voucher detail paths include eligible `SF-*` lots and their registered SN counts in `lines[].available_lots`. Issue the material with a voucher and confirm line-side receipt before scanning the original SN on the parent's `material_bind` step. Direct issue and automatic sign-off are unavailable for these lots. The line-side balance uses category `semi_finished`. An SN can have only one active parent and cannot create an assembly cycle. [Semi-finished stock](../backend/app/Services/Execution/SemiFinishedStockService.php)

Keep preassembly quantity within 1–9999, and preserve tenant-scoped create and batch-scoped allocation UUID replay semantics. `from` identifies the existing reservation to reduce or move. Installation requires a matching released part and target release/step/feeder. Detachment preserves the old edge and places the part into disposition. [Preassembly controller](../backend/app/Http/Controllers/Web/PreassemblyController.php) · [Preassembly inventory](../backend/app/Services/Execution/PreassemblyInventory.php)

### Order readiness and unit shortages

| Method | Path | Request | Response data |
| --- | --- | --- | --- |
| GET | `/api/mes/v1/orders/{workOrder}/readiness` | — | `Readiness` |
| GET | `/api/mes/v1/shortages/pending` | `List` · pending unit shortage requests on visible lines | `Page<ShortagePendingRow>` |
| GET | `/api/mes/v1/orders/units/{serialUnit}/shortages` | `{status?:"open"\|"all"}` · default `open` | `Shortage[]` |
| POST | `/api/mes/v1/orders/units/{serialUnit}/shortages` | `ShortageInput` | `Shortage` · 201 |
| POST | `/api/mes/v1/orders/units/shortages/{shortage}/approve` | — | `Shortage` |
| POST | `/api/mes/v1/orders/units/shortages/{shortage}/reject` | `{reason:S(1500)}` | `Shortage` |
| POST | `/api/mes/v1/orders/shortages/{shortage}/resolve` | `ShortageResolution` | `Shortage` |
| POST | `/api/mes/v1/orders/shortages/{shortage}/cancel` | `ShortageContext & {reason:S(1500)}` | `Shortage` |
| GET | `/station-terminal/inline/shortages` | `{unit_id:Id,status?:"open"}` | `Shortage[]` |
| POST | `/station-terminal/inline/shortages/request` | `ShortageInput & {unit_id:Id}` | `Shortage` · 201 |
| POST | `/station-terminal/inline/shortages/authorize` | `ShortageInput & {unit_id:Id}` plus `ShortageStationApproval` when required | `Shortage` · 201 |
| POST | `/station-terminal/inline/shortages/{shortage}/resolve` | `ShortageResolution` | `Shortage` |
| POST | `/station-terminal/inline/shortages/{shortage}/cancel` | `ShortageContext & {reason:S(1500)}` plus `ShortageStationApproval` when required | `Shortage` |

```text
Readiness = {has_pending_sign:boolean,pending_sign_count:Count,items:ReadinessItem[],steps?:ReadinessStep[],consumables?:ReadinessConsumable[]}
ReadinessItem = {step_no:Id,step_name?:string|null,step_stage?:string|null,release_id:Id,material_id:Id,material_code:string,material_name:string|null,
                 material_revision:string|null,tracking_type:TrackingType|null,capture_mode:TrackingType,material_tracking_type:TrackingType,
                 required_qty:number,installed_qty:number,
                 authorized_short_qty:number,signed_available_qty:number,issued_unsigned_qty:number,
                 warehouse_available_qty:number,shortage_qty:number,warehouse_short_qty:number,
                 status:"ready"|"awaiting_line_sign"|"awaiting_warehouse_issue"|"warehouse_shortage"}
ReadinessStep = {step_no:Id,step_name:string|null,step_stage:string|null,release_id:Id,ready_count:Count,shortage_count:Count,items:ReadinessItem[]}
ReadinessConsumable = {release_id:Id,step_no:Id,step_name:string|null,step_stage:string|null,material_id:Id,
                       material_code:string,material_name:string|null,material_revision:string|null,supply_mode:"factory_consumable",
                       required_qty:number,issued_qty:number,signed_qty:number,warehouse_available_qty:number,
                       shortage_qty:number,warehouse_short_qty:number,
                       status:"ready"|"awaiting_line_sign"|"awaiting_warehouse_issue"|"warehouse_shortage"}
ShortageStationApproval = ({badge_code:string}|{auth_method:"username",username:S(255)}) & {quality_method:"pin"|"password",quality_credential:S(512)}
ShortageContext = {unit_id?:Id,station_id?:Id,step_no?:Id,cycle?:Id,release?:Id}
ShortageKind = "missing_material"|"deferred_sn"
ShortageInput = ShortageContext & {step_no:Id,material_id:Id,material_revision?:S(80)|null,
                                  qty_short:Qty+,kind:ShortageKind,reason:S(1500)}
ShortageResolution = ShortageContext & {scanned_identifier:S(128),quantity:Qty+,substitute_approval_id?:Id|null}
Shortage = {id:Id,work_order_id:Id,serial_unit_id:Id,card_id:Id,step_no:Id,cycle:Id,material_id:Id,
            material_code:string,material_revision:string|null,kind:ShortageKind,reason:string,
            status:"pending"|"open"|"resolved"|"cancelled"|"rejected",qty_short:number,qty_resolved:number,remaining_qty:number,
            resolution_binding_ids:Id[],requested_by:Id|null,requested_at:Time|null,
            authorized_by:Id|null,authorized_at:Time|null,resolved_by:Id|null,resolved_at:Time|null,
            cancelled_by:Id|null,cancelled_at:Time|null,cancel_reason:string|null,
            rejected_by:Id|null,rejected_at:Time|null,reject_reason:string|null}
ShortagePendingRow = Shortage & {status:"pending",order_no:string|null,line_id:Id|null,line_name:string|null,line_code:string|null,
                                 sn:string|null,psn:string|null,unit_label:string|null,step_name:string|null,
                                 material_name:string|null,requested_by_name:string|null}
```

Readiness allocates signed balances, unsigned issues and warehouse stock once across the requirements. The terminal returns `shortage_diagnosis` on the job or with a blocked-start 422. When `has_pending_sign` is true, the operator can open material signing directly. The traveler reports both the number of open records and the number of affected units.

Authorization and cancellation require an administrator, supervisor or quality user. Terminal operators without this authority need a secondary `ShortageStationApproval`. The `username` field accepts a username or email. Unknown, ambiguous and unauthorized accounts receive the same 403 response. Account and badge identification share a limit of 20 attempts per terminal per minute.

Authorization covers the outstanding quantity of a locked step, revision and cycle without issuing stock or recording an installation. `deferred_sn` requires a positive whole number of serial-tracked parts. Resolve `deferred_sn` one registered SN at a time with `quantity:1`. Each resolution records the new binding ID and credits the equivalent BOM quantity for an approved substitute. A remaining balance of at most 0.0001 closes the record as `resolved`. Cancellation records the reason and actor. Open shortages block final quality release, packaging and shipping.

### Terminal session and scan transport

`/mes/terminal` calls `/station-terminal/*` with the same-origin binding cookie, web CSRF on writes and `X-Station-Session` for worker commands. A new worker/login revision or expired worker session invalidates outstanding work. Pairing binds the device to a station for 90 days. The normal badge idle timeout is 30 minutes. Active job participation extends it to 120 minutes by default (`station_terminal.active_job_idle_minutes`), capped by shift end and access expiry. The personal web session and the badge worker remain distinct. Use `X-Mes-Contract: 1` on the existing JSON URLs in this table to request the v2 envelope and projection. Existing clients without this header keep their native response format. New JSON URLs use the v2 format by default. The legacy `/station-terminal` page keeps its existing SPA-independent transport. [Station routes](../backend/routes/station-terminal.php) · [Work routes](../backend/routes/station-terminal-work.php) · [Badge guard](../backend/app/Http/Middleware/AuthenticateStationBadge.php) · [Badge service](../backend/app/Services/Execution/StationBadgeAccess.php)

| Method | Path relative to `/station-terminal` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/session` | — | `TerminalSession` |
| GET | `/inline/bins` | — | `{finished_goods:CodeRef[],semi_finished:CodeRef[],quarantine:CodeRef[]}` |
| POST | `/badge` | `{code:ScanCode,intent:"auto"\|"enter"\|"leave",revision:Count}` | `TerminalSession` |
| GET | `/work` | `{unit?:Id,step?:Id,cycle?:Id,release?:Id}` · all four when focusing a step | `TerminalDesk` |
| POST | `/exceptions` | `OpenException` | `TerminalDesk & {status:"exception_opened",message:string,exception:StationException,clock_paused:boolean}` |
| POST | `/exceptions/{exception}/resolve` | `{operation:UUID,resolution_note?:S(1500)\|null,resume_clock?:boolean}` | `TerminalDesk & {status:"exception_resolved",message:string,exception:StationException,clock_resumed:boolean}` |
| POST | `/scan` | `ScanInput` · code limit 128 | `TerminalReceipt` |
| POST | `/smart-scan` | `ScanInput & {intent?:ScanIntent,badge_revision?:Count}` · code limit 128 | `ScanResult` |
| POST | `/action` | `TerminalAction` | `TerminalReceipt` for work, `Challenge` for `fqc_prepare` |
| GET | `/label/{unit}` | — | `application/pdf` |
| GET | `/sop-media/{media}` | `{order:Id,step:Id,unit?:Id\|null,thumb?:boolean}` | Authorized SOP image. Append `thumb=1` to the supplied URL for a thumbnail. |

```text
TerminalSession = {station:{id:Id,code:string,name:string,line_id:Id,line_name:string|null}|null,
                   terminal:TerminalDevice|null,
                   worker:{id:Id,user_id:Id,name:string,session_id:Token,expires_at:Time,
                           can_operate:boolean,can_material_sign:boolean}|null,
                   pending_material_sign_count:Count|null,
                   revision:Count|null,personal_login:boolean}
Focus = {unit:Id,step:Id,cycle:Id,release:Id}
ScanCode = S(128), excluding Unicode category C control/format characters
ScanInput = {operation:UUID,code:ScanCode,focus?:Focus,selection?:{step:Id,cycle:Id,release:Id}}
ScanIntent = "auto"|"badge"|"unit"|"material"|"preassembly"|"bin"|"carton"|"pallet"|"final_sn"
ScanResult = {kind:"badge",session:TerminalSession} | {kind:"work",receipt:TerminalReceipt}
ExceptionCategory = "barcode_unreadable"|"material_shortage"|"equipment_fault"|"process_quality"|"other_stop"
OpenException = {operation:UUID,category:ExceptionCategory,description:S(1500),pause_clock?:boolean}
                & (Focus | {unit_code_input?:S(128)|null})
StationException = {id:Id,line_id:Id,workstation_id:Id,workstation_code:string|null,workstation_name:string|null,
                    work_order_id:Id|null,order_no:string|null,serial_unit_id:Id|null,serial_no:string|null,
                    unit_code_input:string|null,step_no:Id|null,cycle:Id|null,time_run_id:Id|null,paused_clock:boolean,
                    category:ExceptionCategory,category_label:string,description:string,status:"open"|"resolved",
                    started_at:Time,reported_by:Id,reported_by_name:string|null,resolved_at:Time|null,
                    resolved_by:Id|null,resolved_by_name:string|null,resolution_note:string|null,duration_seconds:Count|null}
StationClock = {id:Id,state:"active"|"paused"|"handoff"|"awaiting_scan",step:Id,station_id:Id,
                participating:boolean,revision:Count,can_stop:boolean,participant_count:Count,handoff_note:string|null}
TerminalDesk = {job:TerminalJob|null,waiting:string|null,queue:[],station_exceptions:StationException[]}
TerminalJob = {order_id:Id,order_no:string,release:Id,step:Id,step_name:string,product:string|null,sop:string|null,
               time_clock:StationClock|null,active_exception:StationException|null,
               unit:Id|null,serial:string|null,cycle:Id|null,waiting:string|null,active:boolean,mine:boolean,
               finish_requested:boolean,presented:boolean,mode:"preparation"|"issue_label"|"launch_process"|
                 "preparation_required"|"confirm_label"|"start"|"work"|"fqc"|"choose"|
                 "rework_open"|"rework_handover"|"rework_claimed"|"store_semi_finished"|"stored",
               end_mode?:"standard"|"semi_finished",semi_finished_stock?:SemiFinishedReceipt|null,
               shortage_diagnosis?:Readiness|null,rework_id?:Id,target_step?:Id,target_step_name?:string,
               recheck_scope?:RecheckScope,recheck_steps?:Id[]|null,recheck_step_labels?:string[],
               rework?:RecheckResult & {recheck_step_labels:string[]},
               test_step?:Id,test_step_name?:string,claimed_by?:Id|null,claimed_by_name?:string|null,
               claimed_at?:Time|null,reason?:string,defect_code?:DefectCodeRef|null,material_progress?:MaterialProgress[],
               preparation?:S(48)|PendingPreparation,text?:string,
               installed_components?:{id:Id,identifier:string,quantity:Qty+,material_id:Id|null,
                 material_code:string|null,lot_number:string|null,can_undo_mistake:boolean}[],
               substitute_approvals?:{id:Id,label:string,actual_material_id:Id,step_no:Id}[],
               can_fqc?:boolean,needs_fqc?:boolean,fqc_status?:"waiting"|"pending"|"released",checks?:string[],
               materials?:MaterialProgress[],
               sop_media?:{id:Id,caption:string|null,url:URL}[],actions:ActionProgress[],next:NextAction|null,choices:StepChoice[]}
MaterialProgress = {id:Id,code:string,name:string|null,tracking_type:TrackingType|null,revision:string|null,
                    capture_mode:TrackingType,material_tracking_type:TrackingType,
                    required:number,installed:number,invalid:Count,bound_identifiers:string[],
                    authorized_short_qty?:number,open_shortages?:{id:Id,kind:ShortageKind,remaining_qty:number,reason:string}[]}
ActionProgress = {id:KeyId,kind:ActionKind,name:string,state:"waiting"|"ready"|"done"|"held",
                  parameters:ActionParameters,recorded:boolean,pending_signers:string[]}
NextAction = {kind:"store_semi_finished",name:string,material:CodeRef} |
             {kind:"manual"|"timed"|"material"|"stock_feeders"|"test"|"ipqc"|"wait"|"legacy_feeders"|
                   "legacy_manual"|"store"|"finish"|"sign"|"inspection_sheet"|"bind_final_sn"|"pack"|"rework_claim"|"rework_handover"|"rework_repair",
              name:string,action_id:KeyId|null,parameters:ActionParameters|null,blockers:string[],
              fields?:{key:string,label:string}[],checks?:string[],
              can_mutual?:boolean,can_ipqc?:boolean,can_supervisor_sign?:boolean,
              needs_ipqc?:boolean,needs_supervisor_sign?:boolean,
              materials?:MaterialProgress[],
              feeders?:{key:S(48),label:string,quantity:Count}[],
              test?:{task:UUID|null,started:boolean,can_test:boolean,can_review:boolean,satisfied:boolean,
                     mode:"manual"|"device"|null,reports:TestRun[]}|null,
              sheet?:SheetRecord|null,signer?:{key:string,role:string}}
StepChoice = {step:Id,cycle:Id,step_name:string}
WorkOutcome = "duplicate"|"choose"|"quality"|"signer"|"started"|"pending"|"finish_cancelled"|"quality_signed"|
              "recorded"|"issued"|"material_saved"|"completed"|"serial_bound"|"inspection_held"|"packed"|
              "preparation_required"|"not_ready"|"sn_jit_candidate"|"misscan_cancelled"|
              "rework_open"|"rework_handover"|"rework_claimed"
PendingPreparation = {id:S(48),name:string,text:string,step_no:Id,step_name:string,station_allowed:boolean,
                      required_station_names:string[]}
TerminalReceipt = TerminalDesk & {status:WorkOutcome,message:string,unit:Id|null,replayed:boolean,
                                  semi_finished_stock?:SemiFinishedReceipt,already_stored?:boolean,
                                  focus?:{step:Id,cycle:Id,release:Id},choices?:StepChoice[],release?:Id,
                                  order_id?:Id,preparation?:PendingPreparation,continuation_token?:S(4096),
                                  serial_no?:string,candidates?:SnCandidate[],candidate?:SnCandidate|null,
                                  blockers?:string[],operation?:UUID,print_jobs?:PrintJob[]}
```

When `job.next.kind` is `store_semi_finished`, send the bin code through `POST /station-terminal/scan` with the current focus. The terminal returns `completed` and `semi_finished_stock`. On the main line, keep the parent unit in focus while scanning the stocked component SN. The same scan endpoint records the material binding.

`GET /station-terminal/work` returns the open records for the station in top-level `station_exceptions`, including when `job` is null. Use this list directly for the terminal banner. `job.time_clock` describes the focused step's clock and `job.active_exception` identifies its open exception. Both may be null. A material-sign-only session gets an empty list.

`POST /station-terminal/exceptions` requires an active operator session and a nonblank description. Send `unit`, `step`, `cycle` and `release` together as top-level fields for a focused unit. With `pause_clock=true` (default), a matching active clock can pause. Before a successful scan, omit all four fields, optionally supply the manually read `unit_code_input` and send `pause_clock=false`. This creates a station-level record. The station rejects a duplicate open exception for the same unit and step, or for the same category without a unit.

`POST /station-terminal/exceptions/{exception}/resolve` records the optional resolution note, resolver, end time and duration. `resume_clock=true` (default) requests resumption of the clock paused by this exception in the same cycle. Resolution can succeed even when the timer cannot resume. Use `clock_paused` and `clock_resumed` in responses for actual outcomes. Both writes use `X-Station-Session` and a fresh `operation` UUID per command. Reuse the original UUID when retrying an uncertain result.

`GET /work` returns `queue: []`. Without an explicit unit focus it restores the operator's own active unit at this station or returns `job: null`. A completed step returns `job: null`, `waiting: null`, and `queue: []`. Scan the next device or rescan the same device to start its next eligible step. A label scan at an eligible first station can confirm the label and start the step together. An unavailable device scan returns 422 with the relevant route step, station, or blocker when the operator can see the device.

For an active step, `job.materials` contains only direct BOM lines requiring binding. When `job.next.kind` is `material`, `job.next.materials` contains the remaining or invalid lines. The prompt requests a core part SN, a lot, or either for a mixed set. Scan a registered purchased part SN for serial tracking. Scanning its parent lot or attempting to bind a consumable returns 422. The unique `bound_identifiers` list shows the part SN for serial components and the lot number for lot bindings.

`GET /station-terminal/material-sign/queue` includes `IssueClassification` on pending `vouchers[].items[]` and `active_voucher.items[]`. The same fields accompany `transfer` in a `verify_required` response and each `candidates[]` entry in a `choose_transfer` response from `POST /station-terminal/material-sign/scan`. Sign for lots requiring line receipt on this desk before scanning individual core parts during assembly.

For `GET /station-terminal/sop-media/{media}`, send the current `X-Station-Session` and preserve the order, step and unit query fields from `job.sop_media[].url`. The server verifies access to the released step and the file digest. With `thumb=1`, eligible JPEG, PNG and WebP images larger than 320 pixels on the longest side are scaled proportionally to a 320-pixel PNG. Small images and images that cannot be resized retain their original bytes and media type. Both variants use `private, no-store`. [SOP media](../backend/app/Services/Execution/RouteSopMedia.php)

A physical SN scan can return `status:"preparation_required"` with `job:null`, `order_id`, `release`, `preparation` and a 180-second `continuation_token`. If `preparation.station_allowed` is false, show `preparation.required_station_names`. Otherwise post `kind:"preparation"` to `/action` with the returned order, release, `preparation.id` as `preparation`, and the token. The token binds the terminal, station, worker session, unit, SN, order, release and current preparation. Use the new token for each remaining item. The last confirmation can confirm the label and start work (`started`) or return `recorded` with rescan instructions. Expired or stale continuations require a fresh physical scan.

An early finish scan returns HTTP 200 with `status:"not_ready"` and `blockers:string[]`. It leaves the job active without requesting completion. Show the missing steps and rescan the SN once they are complete. On first start, ordinary instructions without required acknowledgement can be recorded as displayed. Special operations and required acknowledgements retain their manual checks.

`/smart-scan` uses current station and job state to resolve the code. `badge_revision` is required on the badge branch. Active worker branches require `X-Station-Session`. If a code can resolve to different available commands, require an explicit intent or step choice and preserve job focus. A value too long for the selected underlying barcode type yields 422. An `operation` is scoped to the badge revision for session transitions, or to the worker session for work. The server replays committed receipts for identical input. An expired or switched worker token cannot execute an earlier worker's request. Scan ambiguity in parallel operations uses `choices` and `selection`. Focus checks compare all four IDs before any mutation. [Terminal execution](../backend/app/Services/Execution/StationTerminalExecution.php) · [Work selection](../backend/app/Services/Execution/StationTerminalWork.php) · [Existing work receipt](../backend/app/Http/Controllers/Web/Operator/StationTerminalWorkController.php)

`TerminalAction` has `{operation:UUID,kind}` plus exactly the fields shown for that action. For native `/scan` and `/action` calls, flatten `focus:Focus` into `unit`, `step`, `cycle` and `release`. Send a scan selection as `selected_step`, `selected_cycle` and `selected_release`. `Checks` is `{checks:S(200)[]}` with at most 100 distinct entries. `Records` is `{records?:Record<string,S(250)>}` with up to 16 entries. `StockFeeders` is `{stock_feeders:Record<string,S(32)[]>}` with up to 16 keys and 20 scans per key.

| `kind` | Additional fields |
| --- | --- |
| `preparation` | `{order_id:Id,release:Id,preparation:S(48),continuation_token?:S(4096)}` |
| `issue_label`, `launch_process` | `{order_id:Id,release:Id,code?:S(128)\|null}` |
| `material` | `{focus:Focus,code:S(100),quantity:Qty+,substitute_approval_id?:Id\|null}` |
| `cancel_misscan` | `{focus:Focus,reason?:S(500)\|null}` · returns `misscan_cancelled` for the operator’s own zero-progress start |
| `unbind_mistake` | `{focus:Focus,component_id:Id,reason?:S(500)}` · requires `can_undo_mistake:true` |
| `store` | `{focus:Focus,code:S(100)}` |
| `manual`, `legacy_manual` | `{focus:Focus} & Checks & Records` |
| `legacy_feeders` | `{focus:Focus,feeders:Record<string,S(100)>}` · at most 16 |
| `stock_feeders` | `{focus:Focus} & StockFeeders` |
| `ipqc` | `{focus:Focus,passed:boolean,reason:S(1500)}` |
| `test_match` | `{focus:Focus,run_key:S(120)}` |
| `test_review` | `{focus:Focus,report:Id,reason:S(1500)}` |
| `fqc_prepare` | `{focus:Focus} & Checks` |
| `fqc` | `{focus:Focus} & Checks & Credential` |
| `timed`, `sign`, `test_open`, `test_start`, `continue`, `cancel_finish` | `{focus:Focus}` |

Omitting the approval permits automatic material matching. The active approvals are scoped to the focused step. Use `unbind_mistake` for an eligible component. For an accidental start, `POST /station-terminal/action` with `kind:"cancel_misscan"` releases the operator’s own station claim before a finish request and before any collaboration, installation, test or work record. The operator then scans the unit at the correct station.

### Terminal SN recovery, defects and rework

| Method | Path | Request | Response data |
| --- | --- | --- | --- |
| POST | `/station-terminal/inline/sn-escape/jit-register` | `SnFocus & {serial_no:S(100)}` | `SnRegistration` |
| POST | `/station-terminal/inline/sn-escape/generate-label` | `SnFocus & {kind?:"supervisor"\|"ipqc"}` with approval when required | `SnRegistration & {label_url:URL}` |
| GET | `/station-terminal/inline/sn-escape/label/{serialUnit}` | — | `application/pdf` · generated part label |
| POST | `/station-terminal/inline/label-reprint` | `ReprintInput` | `{receipt_id:Id,unit_id:Id,pdf:URL,document_url:URL}` |
| GET | `/station-terminal/inline/defect-codes` | active codes only | `DefectCode[]` |
| GET | `/station-terminal/inline/bad-parts/options` | `BadPartFilter` | `BadPartOptions` |
| POST | `/station-terminal/inline/bad-part` | `BadPartInput` with terminal context | `BadPartCase` · 201 |
| POST | `/station-terminal/inline/inspection/ng-hold` | `InlineFocus & {reason?:S(1500)\|null,defect_code_id?:Id\|null}` | `{hold_id:Id}` |
| POST | `/station-terminal/inline/bad-parts/{case}/evidences` | multipart `photo` | `BadPartEvidence` · 201 |
| POST | `/station-terminal/inline/rework/claim` | `TerminalRework & {scanned_unit:S(128)}` | `Rework` |
| POST | `/station-terminal/inline/rework/handover` | `TerminalRework & {reason?:S(1500)}` | `Rework` |
| POST | `/station-terminal/inline/rework/repair` | `TerminalRework & {reason:S(1500)}` | `Rework` |

```text
StationApproval = {badge_code:string,quality_method:"pin"|"password",quality_credential:S(512)}
SnCandidate = {lot_id:Id,lot_number:string,material_id:Id,material_code:string,material_name:string,
               revision:string|null,material_revision:string|null,serial_deficit:Count,serial_no:string}
SnFocus = InlineFocus & {station_id?:Id,lot_id?:Id,material_id?:Id}
SnRegistration = {unit_id:Id,lot_id:Id,material_id:Id,serial_unit_id:Id,serial_no:string,
                  binding_id:Id|null,bound:boolean,authorized_by_id:Id|null}
ReprintInput = {unit_id:Id,station_id?:Id,reason:S(500),request_key:UUID} &
               ({mode:"readable",scan:S(128)} | ({mode:"unreadable",evidence:S(500)} & StationApproval))
TerminalRework = ({unit_id:Id}|{scanned_unit:S(128)}) & {station_id?:Id,rework_id?:Id,step?:Id,cycle?:Id,release?:Id}
```

1. An unregistered part scan can return `sn_jit_candidate` with eligible signed lots. `candidate` is set only for a single match. Confirm the part and lot before JIT registration, which binds the part in the same transaction.
2. For a missing label, omit `serial_no` and request generation with supervisory or IPQC approval. Preview `label_url`, attach the label and scan it to install the part. Generation returns `bound:false`. An authorized operator at the original station can reprint the registered label after a material downgrade. Tenant and parent-line checks still apply.
3. When the SN must be supplied later, authorize `deferred_sn` through the shortage endpoint. Keep the outstanding quantity visible until resolution.

Send a fresh `Idempotency-Key` UUID per inline write and reuse it for a retry of the same command. Unit label reprints use the original scan for readable labels and evidence plus a secondary signature for unreadable labels. The `Idempotency-Key` header can supply `request_key`. Send approval fields only in the request body. A signer with `job.next.can_ipqc` can freeze saved NG results with `defect_code_id`. For an installed part, include `InlineFocus` and the binding ID (`component_binding_id` is an alias of `component_id`). Omit the unit focus for unboxing. The current terminal station controls rework claims, handovers and repair records.

### Secondary signatures on a bound terminal

These endpoints return plain JSON. They leave the primary operator and session expiry unchanged. Send the binding cookie and CSRF token, plus `X-Station-Session` if an operator is present. A bound, unoccupied terminal can omit the session header. The signer must be a different person with line access and the permission for the pending task.

| Method | Path | Request | Response |
| --- | --- | --- | --- |
| POST | `/station-terminal/inline/secondary-sign/identify` | `SecondaryFocus & {kind:SecondaryKind} & SignerIdentity` | `{challenge:Token,methods:SignMethod[],signer_id:Id,signer_name:string,expires_at:Time,checks?:string[]}` |
| POST | `/station-terminal/inline/secondary-sign/execute` | `SecondaryFocus & {challenge:S(4096),operation?:UUID,quality_method:SignMethod,quality_credential:S(512),items?:ReviewItem[],checks?:S(200)[]}` | `{status:"signed",kind:SecondaryKind,unit_id:Id,signer_id:Id,message:string}` |

```text
SecondaryFocus = {unit_id:Id,step?:Id,cycle?:Id,release?:Id,action_id?:S(48)}
SecondaryKind = "ipqc"|"supervisor"|"fqc"
SignerIdentity = {method:"badge",badge_code:ScanCode} | {method:"username",username:S(255)}
SignMethod = "pin"|"password"
ReviewItem = {item_id:KeyId,value:string|integer|boolean,note?:S(2000)|null}
```

- `ipqc` requires `execution.quality` and 1–100 measured items with distinct IDs. Send fractions as decimal strings.
- `supervisor` requires `execution.supervise` and signs the current inspection sheet.
- `fqc` requires `execution.fqc`. The terminal job shows the release checklist while FQC is pending. On both occupied and idle terminals, `identify` returns the required labels in `checks` for FQC and an empty list for other roles. Submit every confirmed label in `execute` (up to 100 distinct labels).

Use one of the returned methods within 120 seconds. Execution rechecks the signer, terminal revision, primary session, badge version when identified by badge, unit focus and inspection digest. A stale or consumed challenge returns 409. For a retry within the valid context, the same `operation` and payload replay the signed receipt. Reusing the UUID with changed input returns 409. [Terminal signatures](../backend/app/Http/Controllers/Api/Mes/Execution/TerminalInlineController.php) · [Signature validation](../backend/app/Services/Execution/UnitQualitySignature.php)

Mutual checking uses `POST /station-terminal/inline/inspection/sign/challenge` followed by `POST /station-terminal/inline/inspection/sign` with `role:"mutual"`, `badge_code`, `quality_challenge`, `quality_method` and `quality_credential`. Both calls include `unit_id`, `step`, `cycle`, `release`, `action_id`, `role` and `badge_code`. A badge-only worker with a configured signing PIN can choose `pin`. Password verification requires workbench login. Reissuing the badge invalidates the challenge.

For steps with `min_operators >= 2`, the qualified crew must be present before manual work records, self-inspection entries and completion. Critical steps, special steps and inspections requiring supervisor sign-off also require a qualified second person checked in as `guardian`. [Crew checks](../backend/app/Services/Execution/StepCrew.php)

The terminal job includes `crew_candidates` with `id`, `name`, `username` and nullable `worker_code` for eligible colleagues on the same line, excluding the current operator. It defaults to an empty list on single-operator steps without check-ins. For `POST /station-terminal/crew-checkin` and `POST /api/mes/v1/orders/execution/crew-checkin`, send `credential` and either `user_id` or `identifier` with method `pin` or `password`. An identifier must uniquely match a username or worker code in the current tenant (up to 120 characters). Administrators and supervisors must use PIN or password even if they have an active badge.

### Structured inspection, mobile capture and serial conversion

| Method | Path relative to `/station-terminal` | Request | Response data |
| --- | --- | --- | --- |
| POST | `/inspection-sheets/record` | `{operation:UUID,focus:Focus,action_id:KeyId,version?:Count,values:Record<KeyId,number\|boolean\|string>,note?:S(1500)}` | `SheetRecord` · 201 on creation |
| POST | `/inspection-sheets/{id}/photos` | multipart `{operation:UUID,version:Count,field_id?:KeyId,file:File}` | `{record:SheetRecord,photo:SheetPhoto}` · 201 |
| GET | `/inspection-sheets/{id}/photos/{photo}` | — | stored image media type |
| POST | `/inspection-sheets/{id}/mobile-token` | `{operation:UUID,version:Count,field_id?:KeyId}` | `{url:URL,expires_at:Time}` · 201 |
| POST | `/inspection-sheets/{id}/challenge` | `{focus:Focus,version:Count,role:"self"\|"mutual",signer_badge?:ScanCode}` | `Challenge` |
| POST | `/inspection-sheets/{id}/sign` | `{operation:UUID,focus:Focus,version:Count,role:"self"\|"mutual",signer_badge?:ScanCode,credential?:Credential}` | `{record:SheetRecord,receipt:TerminalReceipt}` |
| POST | `/inspection-sheets/{id}/ng-hold` | `{operation:UUID,focus:Focus,version:Count,reason:S(1500)}` | `{record:SheetRecord,hold:Hold,receipt:TerminalReceipt}` |
| POST | `/bind-final-sn` | `{operation:UUID,focus:Focus,action_id:KeyId,code:S(100),psn?:S(100)}` | `{unit:Unit,old_psn:string,sn:string,receipt:TerminalReceipt}` |

| Method | Path relative to `/api/mes/v1/mobile-photo` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/` | `Authorization: MesPhoto <token>` | `{field_label:string\|null,expires_at:Time,max_bytes:Count,media_types:string[]}` |
| POST | `/` | `Authorization: MesPhoto <token>`, multipart `{upload_id:UUID,file:File}` | `{photo_id:Id,uploaded_at:Time}` · 201 on creation, 200 on replay |

```text
SheetPhoto = Evidence & {field_id:KeyId|null}
SheetRecord = {id:Id,focus:Focus,action_id:KeyId,action_version_id:Id,version:Count,definition:InspectionSheet,
               values:Record<KeyId,number|boolean|string>,note:string|null,result:"ok"|"ng",
               status:"recorded"|"awaiting_signatures"|"signed"|"held",photos:SheetPhoto[],signatures:Signature[],
               hold_id:Id|null,recorded_by:ActorRef,recorded_at:Time}
```

The first record creates a sheet for the action and cycle. Edits compare `version` under lock and increment it, as do uploads and signatures. Bind the frozen schema and all evidence to the same unit, release, step and cycle. Evaluate verdict on the server. `ng` immediately creates a blocking unit hold in the record transaction and returns its ID. `ng-hold` confirms the same hold with the operator's reason and remains idempotent per sheet. Editing cannot clear that hold. Required photos and signatures gate action completion. Sheet edits and evidence attachments stop once signatures start, preserving exactly what was signed. Verify the configured signer roles and craft against live qualified users. Mutual signature requires a second user identified by badge and requires their credential if `mutual_reauth` is set. A mutual badge identifies the signer without changing the terminal's worker session. Bind challenges to signer, station session, sheet version, role and normalized payload for 120 seconds.

Mobile grants authorize only metadata for one intended photo and its upload. Read the token once from the share URL fragment and clear the fragment from browser history. Use the dedicated header with `credentials: 'omit'`. This endpoint accepts the scoped upload grant in place of web session and CSRF, and ignores ambient cookies. Bind grants to tenant, originating actor and worker session, sheet ID and exact version, optional field, and a five-minute expiry. One successful upload consumes the grant. Replays of the same `upload_id` and file return the original receipt within the grant expiry. Reject changed content or stale versions, and recheck grant expiry and revocation before acceptance. Accept JPEG, PNG and WebP images up to 8 MiB, validate decoded content, strip metadata and store privately. Grant metadata and receipt contain no unit details and provide no evidence download capability. The station refreshes its current job after the upload. Reuse image sanitization and controlled evidence access. [Image sanitization](../backend/app/Services/Media/ImageSanitizer.php) · [Quality signatures](../backend/app/Services/Execution/UnitQualitySignature.php)

`bind_final_sn` changes the current physical identifier for the same unit mid-route. Resolve the active PSN against the focused unit, require the frozen action to be ready, normalize the scanned final SN through `UnitSerialisation` and lock the unit and identity allocation before applying uniqueness checks. Keep the PSN as a read-only trace alias and retain the same card, genealogy, inspection records and pass history. After binding, station scans that need physical confirmation must use the final SN. Repeat with the same SN returns the existing binding for the same unit. A different or already-owned SN yields 409. Neither initial label issuance nor this action can obtain a new unit by silently replacing focus. [Serial binding and aliases](../backend/app/Services/Traceability/SerialTraceService.php) · [Unit labels](../backend/app/Services/Execution/UnitLabelService.php)

### Inline testing, packing and print queue

Send `InlineFocus = {unit_id:Id,step:Id,cycle:Id,release:Id}` and an `Idempotency-Key` UUID for inline packaging changes. For untimed packaging, `/station-terminal/inline/packaging` and its work commands require the operator and terminal session that claimed the step. Another terminal scanning the unit cannot take over an active claim. After closing the required containers, the owner rescans the physical SN to request completion before `POST /station-terminal/inline/packaging/put-away`. Ending the session releases ownership and the finish request. A putaway retry checks the original receipt and posted stock document.

| Method | Path relative to `/station-terminal` | Request | Response data |
| --- | --- | --- | --- |
| POST | `/inline/packaging/unpack` | `InlineFocus & {reason:S(1500)}` | `{unit:Unit,package:object,print_jobs:PrintJob[]}` |
| POST | `/inline/packaging/cartons/{carton}/discard` | `InlineFocus` | `{discarded_carton_id:Id,print_jobs:[]}` |
| POST | `/tests/manual` | multipart `TestInput & {original:File}` · original required, up to 10 MiB | `{test:TestRun,receipt:TerminalReceipt}` · 201 |
| POST | `/tests/report` | multipart `{operation:UUID,focus:Focus,task:UUID,original:File}` · up to 10 MiB | `{test:TestRun,receipt:TerminalReceipt}` · 201 |
| POST | `/packing/cartons` | `{operation:UUID,focus:Focus,code?:S(100)}` | `{container:PackContainer,receipt:TerminalReceipt}` · 201 |
| POST | `/packing/cartons/{id}/pack` | `{operation:UUID,focus:Focus,serial:S(100)}` | `{container:PackContainer,receipt:TerminalReceipt}` |
| POST | `/packing/cartons/{id}/close` | `{operation:UUID,focus:Focus}` | `{container:PackContainer,receipt:TerminalReceipt}` |
| POST | `/packing/pallets` | `{operation:UUID,focus:Focus,code?:S(100)}` | `{container:PackContainer,receipt:TerminalReceipt}` · 201 |
| POST | `/packing/pallets/{id}/pack` | `{operation:UUID,focus:Focus,carton_code:S(100)}` | `{container:PackContainer,receipt:TerminalReceipt}` |
| POST | `/packing/pallets/{id}/close` | `{operation:UUID,focus:Focus}` | `{container:PackContainer,receipt:TerminalReceipt}` |
| POST | `/packing/finished-goods/putaway` | `{operation:UUID,focus:Focus,bin:S(100),container?:{type:"carton"\|"pallet",id:Id}}` | `{stock_document:StockDoc,receipt:TerminalReceipt}` |
| GET | `/print-queue` | `List & {status?:PrintState}` | `Page<PrintJob>` |
| POST | `/print-queue` | `{operation:UUID,focus:Focus,type:PrintType,subject_id:Id,reason?:S(1500)}` | `PrintJob` · 201 |
| POST | `/print-queue/{id}/result` | `{operation:UUID,status:"printed"\|"failed",message?:S(500)}` | `PrintJob` |
| GET | `/print-queue/{id}/document` | — | `application/pdf` |

```text
TestInput = {operation:UUID,focus:Focus,task:UUID,run_key:S(120),verdict:"pass"|"fail"|"rework",
             ended_at:Time,measurements:{id:S(100),value:number,unit?:S(30)|null}[],reason:S(1500)}
TestRun = {id:Id,run_key:string|null,step:Id|null,cycle:Id|null,source:"device"|"manual"|"legacy",
           status:"pending"|"pending_review"|"recorded"|"rejected"|"interrupted",verdict:"pass"|"fail"|"rework"|null,tested_at:Time|null,
           measurements:Measurement[],original:Evidence|null}
Measurement = {id:string,value:number|boolean|string,unit:string|null,min:number|null,max:number|null,pass:boolean|null}
PackContainer = {id:Id,type:"carton"|"pallet",code:string,status:"open"|"closed",units:Unit[],carton_ids:Id[],label_url:URL|null}
PrintType = "unit"|"carton"|"pallet"|"packing_list"
PrintState = "queued"|"printed"|"failed"
PrintJob = {id:Id,type:PrintType,subject_id:Id,status:PrintState,document_url:URL,queued_at:Time,message:string|null}
```

Manual test requires the frozen `manual` policy and an authorized actor. Verify the task against the focused unit, cycle and station, require the configured measurements and original file, and apply report policy limits and discrepancy review before counting a test as accepted. Encode multipart objects and arrays as JSON strings for the named form field and parse them before validation. Packaging checks identity, release, compatibility, quality gates, holds and container state under lock. Carton and pallet close may enqueue a label. Putaway posts finished-goods inventory once through `StockDocumentService`. Print queue status is per station and independent of successful pack/close. Queue and scanner remain available while a print is pending or fails. [Test report controller](../backend/app/Http/Controllers/Web/Operator/TestReportController.php) · [Test policy](../backend/app/Services/Execution/Testing/TestReportPolicy.php) · [Packing](../backend/app/Services/Packaging/UnitPackingService.php) · [Finished goods](../backend/app/Services/Execution/FinishedGoodsService.php)

## Quality and bad-part closed loop

### Tablet process inspection (IPQC)

The tablet has three tabs, `过程巡检 IPQC`, `坏件隔离与拍照` and `返工复检与放行`. The NG hold dialog selects an active defect code. Open unit shortages remain visible during inspection.

巡检详情的 `mutual_reauth_methods` 仅在已配置 PIN 时包含 `pin`，仅允许可登录工作台且未停用的本地账号使用 `password`。AD 账号未设置 PIN 时返回空数组。

The quality workbench and `/mes/ipqc` use the personal session cookie. Queue, lookup and detail require `execution.quality` and respect tenant and work-order line visibility. The quality summary also accepts `execution.fqc` and returns zero for `pending_ipqc` without the quality grant.

| Method | Path | Query | Response |
| --- | --- | --- | --- |
| GET | `/api/mes/v1/quality/summary` | — | `data` includes `pending_ipqc:Count` for actionable unit steps across visible lines, `pending_fqc:Count` for units ready for final inspection and `shortage_blocked_fqc:Count` for units awaiting shortage resolution. |
| GET | `/api/mes/v1/quality/ipqc-queue` | `line_id?,status?,q?,page?,per_page?` | Top-level `data` array, `meta` pagination, `lines` and `counts`. Search by SN, PSN or order number. |
| GET | `/api/mes/v1/quality/ipqc-spot-units` | `line_id?,q?,page?,per_page?` | Active units visible to the inspector, with top-level `data`, `lines` and `meta`. Search SN, PSN or order number. Each row includes `unit_id,sn,psn,order_no,line_name,product_name,spot_check_count,has_open_hold`. |
| GET | `/api/mes/v1/quality/ipqc-lookup` | `q,all_steps?:boolean` | Exact SN or PSN lookup returns the same detail as the unit endpoint, with the preferred step selected. |
| GET | `/api/mes/v1/quality/ipqc-units/{serialUnit}` | `step?,cycle?,all_steps?:boolean` | `data` includes `unit_id,unit,order,release,step,steps,active_step,unit_spot_checks`. An unknown step gives 404 and a supplied stale cycle gives 409. |
| GET | `/api/mes/v1/orders/{workOrder}/sop-media/{media}` | `unit_id?,thumb?` | Order viewers and scoped users with `execution.quality` may read authorized release media. Keep `unit_id` to pin the unit release. Use `thumb=1` for the thumbnail and omit it for the original. |

The default `status=actionable` combines `ready` and `ng`. Those filters map to `queue_state` and count keys `ready_for_ipqc` and `ipqc_ng` respectively. Other filters are `waiting_self`, `held` and `all`. Counts apply after line and text filtering and before status filtering and pagination. A row identifies the unit, order, line, `step_no`, station, cycle and operator and includes `reinspection`, `completed_ipqc` and `total_ipqc`. Detail may also show completed or unavailable steps. The selected step supplies `sop.media[].{thumb_url,url}`, hold information and `inspection` with sheets, self values, IPQC values, evidence, signatures and the current gate.

Lookup and detail default to the review workflow. Send `all_steps=1` to include steps without structured sheets. Each step exposes `has_sheets`, `reached`, `can_spot_check`, a nullable `spot_check_blocker` and `spot_check_count`. The selected step includes `active_step.spot_checks: SpotCheck[]` across cycles. The unit's `unit_spot_checks` contains up to 50 recent records across all steps, newest first, with `step_name`.

When `can_spot_check` is true, submit `POST /api/mes/v1/quality/ipqc` with `{unit_id,step,station_id?,passed,batch_scope?,notes}`. Supply the assigned station when available and a nonempty observation of up to 1,500 characters. A pass records the observation without blocking production or completing a required sheet review. A failure freezes this unit by default or the in-process batch with `batch_scope:true`. The endpoint returns the created record with HTTP 201.

For structured review, use the boolean `steps[].editable` and `active_step.editable` flags to enable recording, mutual signing and NG holds. Finished production steps, unavailable steps and steps awaiting station assignment are read-only for review. A held step only permits evidence changes for listed failures when a station is assigned. If the flag is absent, treat `held`, `unavailable` and `completed` as read-only for review and signing.

All writes below include `{step,cycle,release,station_id}` from the selected unit step. Send the sheet ID as `action_id` and the item definition ID as `item_id`.

| Method | Path | Additional request fields | Response data |
| --- | --- | --- | --- |
| POST | `/api/mes/v1/orders/units/{serialUnit}/inspection/record` | `{action_id,inspector_role:"ipqc",items:[{item_id,value,note?}]}` | Updated sheet state |
| POST | `/api/mes/v1/orders/units/{serialUnit}/inspection/evidence` | Multipart `action_id,item_id,photo` | `{evidence}` · 201 |
| POST | `/api/mes/v1/orders/units/{serialUnit}/inspection/mobile-token` | `{action_id,item_id}` | `{id,url,upload_url,expires_at,max_uploads}` · 201. Operators and users with `execution.quality` may issue a mobile photo grant under the same station, cycle and failed-item restrictions as direct uploads. |
| DELETE | `/api/mes/v1/orders/units/{serialUnit}/inspection/evidence/{evidence}` | `{action_id?,item_id?,reason:S(1500)}` | `{id,invalidated_at}` |
| GET | `/api/mes/v1/orders/units/{serialUnit}/inspection/evidence/{evidence}` | — | Verified photo bytes for authorized operators, quality staff, supervisors or FQC reviewers with both `execution.fqc` and `view work orders`. Tenant, unit and line visibility still apply. |
| POST | `/api/mes/v1/orders/units/{serialUnit}/inspection/sign` | `{action_id,role:"mutual",quality_method,quality_credential?}` | Updated sheet state |
| POST | `/api/mes/v1/orders/units/{serialUnit}/inspection/ng-hold` | `{reason?:S(1500)\|null,defect_code_id?:Id\|null}` | `{hold_id}` for the active inspection hold |

For each `ipqc_verify` item the inspector reviews the operator's read-only value, verdict, recorder and note, then enters an independent value manually. The self-inspection must be recorded first and its recorder cannot verify that item. Submit booleans as JSON booleans and fractional measurements as decimal strings. Notes allow 2,000 characters. Send only edited items, one sheet per request. Refreshes preserve unsaved entries for the same unit, step and cycle.

In addition to the operator workflow, `execution.quality` permits adding and invalidating inspection photos and freezing a unit for a recorded self or IPQC failure. The tablet submits JPEG, PNG or WebP up to 8 MiB. During a hold, evidence changes are restricted to the listed failed items in that cycle. After rework, use the new cycle for retest and clear the hold through the quality workbench.

Mutual signing requires a different person from every self-inspection recorder on the sheet. Resolve missing required values, missing IPQC reviews, missing photos and invalid evidence first. Use `quality_method:"session"` unless `mutual_reauth` requires a personal PIN or password (`pin` or `password` with `quality_credential`). Quality and FQC signers are exempt from routine operator certification checks for mutual signing. Line access, station assignment, signer eligibility and any explicit `mutual_craft` requirement still apply. Operator signers retain their certification checks. [IPQC queue](../backend/app/Services/Execution/IpqcQueueService.php) · [Inspection rules](../backend/app/Services/Execution/ProcessInspectionService.php)

### IQC plans, sampling and disposition

| Method | Path relative to `/api/mes/v1/quality` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/inspections` | `List & {material_id?:Id,lot_number?:S(100),status?:IqcStatus,date_from?:Date,date_to?:Date}` | `Page<Iqc>` |
| POST | `/inspections` | `Key`, `{material_id:Id,lot_number:S(100),quantity_received?:Qty,inspection_plan_id?:Id,supplier_lot_ref?:S(100),source_container_no?:S(100)}` | `Iqc` · 201 |
| GET | `/inspections/{id}` | — | `Iqc` |
| PATCH | `/inspections/{id}/results/{result}` | `{value_numeric?:number,value_boolean?:boolean,value_text?:S(1000),notes?:S(1000)}` · one value matching criterion | `IqcResult` |
| POST | `/inspections/{id}/complete` | `Key`, `{notes?:S(2000)}` | `Iqc` |
| POST | `/inspections/{id}/disposition` | `Key`, `{disposition:IqcDecision,notes?:S(2000)}` | `Iqc` |
| POST | `/inspections/{id}/sampling` | `Key`, multipart `{sampled_qty:Id,defective_qty:Count,defect_category?:S(100),notes?:S(1200),photo?:File}` | `IqcSample` · 201 |
| GET | `/inspections/{id}/sampling/photo` | — | stored image media type |
| GET | `/inspection-plans` | `List & {material_id?:Id,status?:IqcPlanState}` | `Page<IqcPlan>` |
| POST | `/inspection-plans` | `IqcPlanInput` | `IqcPlan` · 201 |
| GET | `/inspection-plans/{id}` | — | `IqcPlan` |
| PATCH | `/inspection-plans/{id}` | `Patch<IqcPlanInput>` | `IqcPlan` |
| POST | `/inspection-plans/{id}/publish` | `Key`, `{}` | `IqcPlan` |
| POST | `/sampling-rules` | `Key`, `SamplingInput` | `SamplingRule` · 201 |

```text
IqcStatus = "pending"|"pass"|"fail"|"conditional_pass"
IqcDecision = "accept"|"accept_with_deviation"|"rework"|"scrap"|"return_to_supplier"|"quarantine"|"reject"
IqcPlanState = "draft"|"published"|"superseded"
CriterionInput = {name:S(150),type:"visual"|"measurement"|"functional"|"pass_fail",
                  required?:boolean,unit?:S(30)|null,spec_min?:number|null,spec_max?:number|null}
IqcPlanInput = {name:S(150),description?:string|null,material_id?:Id|null,material_type_id?:Id|null,
                criteria:CriterionInput[]}
IqcPlan = IqcPlanInput & {id:Id,version:Id,status:IqcPlanState,published_at:Time|null}
IqcResult = {id:Id,criterion:CriterionInput,value_numeric:number|null,value_boolean:boolean|null,
             value_text:string|null,notes:string|null,passed:boolean|null}
Iqc = {id:Id,material:CodeRef,lot_number:string,quantity_received:Qty|null,inspection_plan_id:Id|null,
       plan_version:Id|null,status:IqcStatus,disposition:IqcDecision|"pending",results:IqcResult[],sample:IqcSample|null,
       inspector:ActorRef,started_at:Time,completed_at:Time|null,issue_id:Id|null}
SamplingInput = {plan_id:Id,revision?:S(80)|null,sip_ref:S(120),aql:S(40),
                 bands:{min:Id,max:Id,size:Id,accept:Count,reject:Id}[],photo:boolean}
SamplingRule = SamplingInput & {id:Id,version:Id,published_at:Time}
IqcSample = {inspection_id:Id,sampling_rule_id:Id,sampled_qty:Count,defective_qty:Count,defect_category:string|null,
             verdict:"pass"|"fail",notes:string|null,photo:Evidence|null,recorded_by:ActorRef,recorded_at:Time}
```

`inspections.perform` and inspection policy authorize measurement and completion. `inspections.disposition` authorizes lot disposition. Pin the applicable published plan and sampling rule. Plans may target a material, a material type, or be generic. Sample bands must satisfy the frozen sample and defect cutoffs, and photos follow the rule and the station image limits. Return a separate inspection status and disposition so completion alone never implies the lot was released. [Inspection API](../backend/app/Http/Controllers/Api/V1/InspectionController.php) · [Plan versions](../backend/app/Services/Quality/InspectionPlanVersionService.php) · [Receiving sampling](../backend/app/Services/Quality/ReceivingSamplingService.php) · [Disposition](../backend/app/Services/Quality/DispositionService.php)

### Route approval, holds and containment

| Method | Path relative to `/api/mes/v1/quality` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/route-approvals` | `List & {line_id?:Id,state?:"pending"\|"approved"}` | `Page<{revision:Revision,token:ULID,fingerprint:Sha256,state:"pending"\|"approved",may_approve:boolean}>` |
| GET | `/holds` | `List & {unit_id?:Id,batch_id?:Id,active?:boolean,severity?:"minor"\|"major"\|"critical"\|"severe"}` · `severe` includes `major` and `critical` | `Page<Hold>` with `meta.recovery_bins:RecoveryBin[]`, `meta.rework_operators:ReworkOperator[]` and `meta.pending_recoveries:PendingRecovery[]` |
| GET | `/holds/impact` | `{lot_id:Id}\|{lot_number:S(128)}\|{q:S(128)}` | `LotImpact` for an exact lookup, `{lots:LotCandidate[]}` for `q` |
| POST | `/holds/lot-stop` | `{lot_id:Id,reason:S(1000)}` | `LotStop` · 201 |
| POST | `/holds/clear/signature` | `HoldClear` | `Challenge` |
| POST | `/holds/clear` | `HoldClear & Credential` | `{unit:Unit,hold:HoldRecord,rework:Rework\|null}` or `LotStop` |

```text
QualityUnit = {unit_id:Id}|{serial:S(128)}
HoldRecord = {id:Id,batch_id:Id,card_id:Id|null,step_no:Id|null,kind:string,reason:string,defect_code_id:Id|null,
              raised_by:Id|null,created_at:Time,cleared_by:Id|null,cleared_at:Time|null}
HoldStage = "open_rework"|"claim_rework"|"repair_rework"|"awaiting_reinspection"|"ready_to_clear"|
            "authorize_retest"|"other"|"cleared"
RouteEdge = {from:Id,to:Id}
FrozenFailureRouting = {mode:"route_back"|"direct_recheck"|"quality_review",target_step:Id,target_step_id?:KeyId,
                        cascade_recheck_steps?:Id[],allow_concession:boolean}
FrozenDisposition = {mode:"rework_retest"|"direct_retest",target_step:Id,target_step_id:KeyId}
RetestOffer = FrozenDisposition & {report_id:Id,test_step:Id,run_key:string,can_sign:boolean,pending_review:boolean,
                                   failure_routing:FrozenFailureRouting|null,baseline_recheck_steps:Id[]}
HoldStep = {number:Id,name:string,test:boolean,stations:CodeRef[],completed:boolean,is_packing:boolean,
            failure_routing:FrozenFailureRouting|null,quality_disposition:FrozenDisposition|null}
HoldRework = RecheckResult & {id:Id,status:ReworkState,reason:string,target_step:Id,target_step_name:string|null,
              test_step:Id,test_step_name:string|null,claimed_by:Id|null,claimed_by_name:string|null,
              claimed_at:Time|null,repaired_at:Time|null,handover_count:Count,last_handover_from:Id|null,
              last_handover_from_name:string|null,last_handover_at:Time|null,reassigned_by:Id|null,
              reassigned_by_name:string|null,reassigned_at:Time|null,
              max_rework_override_by:Id|null,max_rework_override_reason:string|null}
FailedReport = {id:Id,step:Id,step_name:string|null,created_at:Time}
Hold = HoldRecord & {unit_id:Id|null,serial:string|null,order_id:Id,order_no:string,step_name:string|null,
                     defect_code:DefectCodeRef|null,
                     route_steps:HoldStep[],route_edges:RouteEdge[],station_choices:CodeRef[],claimed_station_id:Id|null,
                     failure_routing:FrozenFailureRouting|null,quality_disposition:FrozenDisposition|null,
                     rework:HoldRework|null,failed_report:FailedReport|null,allow_concession:boolean,
                     can_open_rework:boolean,can_clear:boolean,stage:HoldStage,
                     can_standard_clear:boolean,reinspection_ready:boolean,guidance_stage:HoldStage,guidance_text:string}
ReworkOperator = {id:Id,name:string,username:string|null}
PendingRecovery = {id:Id,unit_id:Id,serial_unit_id:Id,psn:string|null,serial_no:string|null,work_order_id:Id,
                   order_no:string,binding_id:Id|null,preassembly_binding_id:Id|null,identifier:string|null,
                   approved_at:Time|null,removed_at:Time|null,decision:null}
RecoveryBin = CodeRef & {warehouse_code:string|null,warehouse_name:string|null}
HoldClear = (QualityUnit & {hold_id:Id,reason:S(1500),disposition?:"concession",concession_ref?:S(200)}) |
            {stop_id:Id,reason:S(1500)}
LotCandidate = {id:Id,lot_number:string,supplier_lot_no:string|null,status:string,material:CodeRef|null,is_stopped:boolean}
LotImpact = {lot:{id:Id,lot_number:string,status:string},affected_units:Unit[],active_stop:LotStop|null,history:LotStop[]}
LotStop = {id:Id,material_lot_id:Id,reason:string,stopped_by:Id,stopped_at:Time,
           released_by:Id|null,released_at:Time|null,release_reason:string|null}
```

`GET /holds` includes the pinned route, open rework and current guidance for each hold. A batch hold has no individual `card_id`, `unit_id` or `serial`. For a unit, `serial` uses the final SN when available and otherwise the PSN. `station_choices` describes the rework target when a ticket is open. Prefer `claimed_station_id`, then the only available station if there is one. Every page includes `meta.recovery_bins` ordered by code, even if the hold list is empty. Bins must be active, outside quarantine and in an active material or mixed warehouse of the same tenant.

Use `guidance_stage` to choose the next action and display `guidance_text` alongside it. Open, claim and repair lead to reinspection on the traveler. Refresh the hold after reinspection and offer standard signed release at `ready_to_clear`. Offer concession only when `allow_concession` is true. `authorize_retest` requires an unreviewed `failed_report` on a test hold. Send its `step` and `id` together as `step` and `report_id`. The server rechecks eligibility on submission.

Send one lookup key to `GET /holds/impact`. An unknown `lot_number` returns 404. Retry with `q` to search lot number, supplier lot number and material code or name. The result contains up to 20 candidates ordered by lot number and ID, with `lots:[]` for no matches. Use the selected candidate's `id` as `lot_id` for the affected units and stop history. Release an active stop through both `/holds/clear` signature steps with `stop_id` and `reason` alone before adding credentials.

For both `process_inspection` and `ipqc`, `HoldClear` contains `hold_id`, `reason`, and either `unit_id` or `serial`. Controlled concession requires both `disposition:"concession"` and `concession_ref:S(200)`. Omit both fields for standard release. Use `gate.ng_items` and `gate.ng_ipqc_items` to identify unresolved failures. A conceded result retains the original measured verdict.

The approval queue submits the same engineering route approval mutation with the selected token and fingerprint. Hold clear and lot release require quality and a payload-bound signature. Existing holds from inspection, tests or stopped lots remain effective until their governing disposition is resolved. A bad-part hold can only close via the case. Scope checks include affected units derived from exact lot bindings. [Quality API](../backend/app/Http/Controllers/Api/Mes/Execution/QualityController.php) · [Lot stop](../backend/app/Services/Quality/MaterialLotStopService.php) · [Unit quality](../backend/app/Services/Execution/UnitQualityService.php)

### Bad-part cases, rework, scrap and FQC

| Method | Path relative to `/api/mes/v1/quality` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/defect-codes` | `{q?:S(120),category?:DefectCategory,severity?:DefectSeverity,is_active?:boolean}` | `DefectCode[]` |
| POST | `/defect-codes` | `DefectCodeInput` | `DefectCode` · 201 |
| PUT, PATCH | `/defect-codes/{defectCode}` | `Patch<DefectCodeInput>` | `DefectCode` |
| DELETE | `/defect-codes/{defectCode}` | — | `{id:Id}` |
| GET | `/bad-parts/options` | `BadPartFilter` | `BadPartOptions` |
| GET | `/bad-parts` | `List & {status?:BadPartState,work_order_id?:Id,unit_id?:Id}` | `Page<BadPartCase>` with `meta.quarantine_bins: QuarantineBin[]` |
| POST | `/bad-parts` | `BadPartInput` | `BadPartCase` · 201 |
| GET | `/bad-parts/{case}` | — | `BadPartCase` |
| GET | `/bad-parts/{case}/evidences` | — | `BadPartEvidence[]` |
| POST | `/bad-parts/{case}/evidences` | multipart `photo` | `BadPartEvidence` · 201 |
| GET | `/bad-parts/{case}/evidences/{evidence}` | — | inline image |
| DELETE | `/bad-parts/{case}/evidences/{badPartEvidence?}` | `{evidence_id:Id}` when the path omits the ID | `{id:Id}` |
| POST | `/bad-parts/{case}/dispose` | `{disposition:QuarantineDisposition,reference?:S(120),notes?:S(1500)}` | `BadPartCase` |
| POST | `/bad-parts/{case}/quarantine-scan` | `{bin_code:S(128),code?:S(128)}` | `BadPartCase` |
| POST | `/bad-parts/{case}/emergency-reissue` | `{notes?:S(1500)}` | `{case:BadPartCase,voucher:Voucher}` · 201 |
| POST | `/bad-parts/{case}/reinstall` | `ReinstallInput` | `BadPartCase` |
| POST | `/bad-parts/{case}/close` | `CloseEvidence` | `BadPartCase` |
| POST | `/bad-parts/{case}/cancel` | `{reason:S(1500)}` | `BadPartCase` |
| POST | `/ipqc` | `{unit_id:Id,step:Id,passed:boolean,notes:S(1500),batch_scope?:boolean,station_id?:Id,defect_code_id?:Id\|null}` | IPQC record · 201 |
| POST | `/rework` | `QualityUnit & RecheckInput & {step:Id,test_step:Id,reason:S(1500),max_rework_override_reason?:S(1500)}` | `Rework` · 201 |
| POST | `/rework/claim` | `QualityUnit & {station_id?:Id,scanned_unit:S(128)}` | `Rework` |
| POST | `/rework/handover` | `ReworkChange & {scanned_unit?:S(128)}` | `Rework` |
| POST | `/rework/release-claim` | `ReworkChange & {scanned_unit?:S(128)}` | `Rework` |
| POST | `/rework/reassign` | `ReworkChange & {target_user_id:Id}` | `Rework` |
| POST | `/rework/repair` | `QualityUnit & {station_id?:Id,reason:S(1500)}` | `Rework` |
| POST | `/rework/authorize-retest/signature` | `RetestInput` | `Challenge` |
| POST | `/rework/authorize-retest` | `RetestInput & Credential` | `{unit:Unit,hold:null,rework:Rework\|null}` |
| POST | `/scrap` | `QualityUnit & {order_id?:Id,approval_reference:S(150),approved_by_name:S(100),approved_on:Date,reason:S(1500)}` | `{unit:Unit,order_id:Id}` · 201 |
| POST | `/scrap/replacement` | `QualityUnit & {order_id?:Id}` | `{unit:Unit,order_id:Id}` · 201 |
| POST | `/salvage` | `{binding_id:Id,part?:S(255),reason:S(1000)}` | `Recovery` |
| POST | `/salvage/{binding}/release/signature` | `RecoveryRelease` | `Challenge` |
| POST | `/salvage/{binding}/release` | `RecoveryRelease & Credential` | `Recovery` |
| POST | `/salvage/{binding}/reject/signature` | `{reason:S(1000)}` | `Challenge` |
| POST | `/salvage/{binding}/reject` | `{reason:S(1000)} & Credential` | `Recovery` |
| POST | `/fqc/signature` | `{unit_id:Id,checks:S(200)[],station_id?:Id}` | `Challenge` |
| POST | `/fqc` | `{unit_id:Id,checks:S(200)[],station_id?:Id} & Credential` | Signed FQC result |
| POST | `/fqc/reject` | `RecheckInput & {unit_id:Id,target_step:Id,reason:S(1500),retest_step?:Id,max_rework_override_reason?:S(1500)}` | `Rework` · 201 |

```text
BindingRef = {kind:"component"|"preassembly",id:Id}
QuarantineBin = {id:Id,code:S(128),name:string,warehouse_code:string|null,warehouse_name:string|null}
DefectCategory = "assembly"|"electrical"|"piping"|"leak_test"|"appearance"|"incoming"|"other"
DefectSeverity = "minor"|"major"|"critical"
DefectCodeInput = {code:S(40),name:S(120),category:DefectCategory,severity?:DefectSeverity,
                   is_active?:boolean,sort_order?:Count}
DefectCodeRef = {id:Id,code:string,name:string,category:DefectCategory,severity:DefectSeverity}
DefectCode = DefectCodeRef & {is_active:boolean,sort_order:Count}
BadPartFilter = {work_order_id?:Id,unit_id?:Id,step?:Id}
BadPartOptions = {work_orders:{id:Id,order_no:string,line_id:Id,status:OrderStatus,execution_release_id:Id}[],
                  units:{id:Id,work_order_id:Id,serial_no:string|null,psn:string|null,status:string}[],
                  installed_components:{id:Id,serial_unit_id:Id,identifier:string,step_no:Id|null,
                    material_id:Id|null,material_lot_id:Id|null,material_revision:string|null,quantity:Qty+}[],
                  signed_lots:SignedLot[],defect_codes:DefectCodeRef[],quarantine_bins:QuarantineBin[]}
SignedLot = {id:Id,material_lot_id:Id,lot_number:string,material_id:Id,material_code:string,material_name:string,
             material_revision:string|null,net_received:number,available_quantity:number,serial_deficit:Count|null}
BadPartInput = {defect_reason:S(1500),defect_code_id?:Id,defective_identifier?:S(128),station_id?:Id,
                material_revision?:S(80)|null} & (UnitBadPart | UnboxingBadPart)
UnitBadPart = {unit_id:Id,step?:Id,cycle?:Id,release?:Id,component_id?:Id,material_id?:Id,material_lot_id?:Id,quantity?:Qty+,
               raise_hold?:boolean,retest_step_no?:Id,max_rework_override_reason?:S(1500)}
UnboxingBadPart = {work_order_id:Id,material_id:Id,material_lot_id:Id,quantity:Qty+,step?:Id,raise_hold?:false}
BadPartEvidence = {id:Id,bad_part_case_id:Id,original_name:string,mime_type:string,size_bytes:Count,
                   sha256:Sha256,uploaded_by:Id,uploaded_at:Time,download_url:URL}
QuarantineDisposition = "scrapped"|"returned_to_supplier"|"reinspected_ok"
ReplacementSource = "emergency_voucher"|"lineside_pool"
BadPartState = "registered"|"quarantined"|"reissue_requested"|"reissued"|"reinstalled"|"closed"|"cancelled"
BadPartCase = {id:Id,case_no:string,status:BadPartState,work_order_id:Id,serial_unit_id:Id|null,step_no:Id|null,
               material_id:Id|null,material_lot_id:Id|null,defect_code_id:Id|null,replacement_source_mode:ReplacementSource|null,
               quarantine_disposition:QuarantineDisposition|null,quarantine_disposition_notes:string|null,
               quarantine_disposition_ref:string|null,quarantine_disposed_by:Id|null,quarantine_disposed_at:Time|null,
               quarantine_stock_document_id:Id|null,
               defect_reason:string,quantity:Qty+,removed_component_id:Id|null,emergency_voucher_id:Id|null,
               replacement_binding_after_id:Count|null,replacement_binding_ids:Id[]|null,
               candidate_replacement_bindings?:ReplacementBinding[],eligible_close_evidences?:EvidenceOption[],
               close_ipqc_step_no:integer|null,verified_pass_id:Id|null,closed_at:Time|null}
ReplacementBinding = {id:Id,identifier:string,quantity:Qty+,material_lot_id:Id|null,
                      substitute_approval_id:Id|null,bound_at:Time}
ReplacementInput = {replacement_identifier:S(128),quantity?:Qty+,substitute_approval_id?:Id}
ReinstallInput = {station_id?:Id,repair_notes?:S(1500),replacement_source_mode?:ReplacementSource} &
                  ({replacements:ReplacementInput[]}|{replacement_binding_ids:Id[]})
EvidenceOption = {type:"retest_id"|"reinspection_id"|"structured_reinspection_hold_id"|"verified_pass_id",id:Id,label:string}
CloseEvidence = {retest_id:Id}|{reinspection_id:Id}|{structured_reinspection_hold_id:Id}|{verified_pass_id:Id}
ReworkState = "open"|"claimed"|"awaiting_retest"|"closed"|"retest_failed"|"cancelled"
ReworkChange = QualityUnit & {station_id?:Id,rework_id?:Id,step?:Id,cycle?:Id,release?:Id,reason?:S(1500)}
RecheckScope = "full_downstream"|"targeted"
RecheckInput = {recheck_scope?:RecheckScope|null,recheck_steps?:Id[]|null}
RecheckResult = {recheck_scope:RecheckScope,recheck_steps:Id[]|null}
Rework = RecheckResult & {id:Id,card_id:Id,target_step:Id,test_step:Id,status:ReworkState,reason:string,
          claimed_by:Id|null,claimed_at:Time|null,handover_count:Count,last_handover_from:Id|null,
          last_handover_at:Time|null,reassigned_by:Id|null,reassigned_at:Time|null,
          max_rework_override_by:Id|null,max_rework_override_reason:string|null,
          repair_notes:string|null,created_at:Time,repaired_at:Time|null,closed_at:Time|null}
RetestInput = QualityUnit & RecheckInput & {step:Id,report_id:Id,reason:S(1500),max_rework_override_reason?:S(1500)}
RecoveryRelease = {location:S(100),reason:S(1000)}
Recovery = {id:Id,binding_id:Id,approved_at:Time|null,removed_at:Time|null,decision:"released"|"rejected"|null,
            recovered_lot_id:Id|null,decided_at:Time|null}
```

Defect code maintenance requires Admin, quality or supervisory access. Codes are unique within the tenant and contain no whitespace. Severity defaults to `major`, activation to `true` and sort order to zero. The workbench list includes inactive rows unless filtered. Terminal and bad-part selectors only offer active codes.

`GET /api/mes/v1/quality/holds` includes undecided component and preassembly recoveries in `meta.pending_recoveries` even before a unit search. A hold or rework can end while a recovery still awaits disposition. Select a reassignment target from `meta.rework_operators`. Handover transfers a claimed job to the receiving operator. Releasing the claim returns it to the open queue. Reassignment selects an eligible operator explicitly. Supply the current rework ID, step, cycle and release to detect stale commands.

**Recheck scope.** For process inspection, IPQC and ordinary test failures, `POST /rework` uses `step` as the repair target and `test_step` as the reinspection endpoint. Send up to 50 distinct JSON integers from 1 to 999999 in `recheck_steps`. Numeric strings and booleans return 422. Candidates must be reachable from the target and lead to the endpoint in the frozen route. The server adds both endpoints automatically. An explicit selection must include every applicable intermediate step in `failure_routing.cascade_recheck_steps`. Omitting a mandatory step or including an unrelated step returns 422.

| Request | Effect |
| --- | --- |
| Omit both fields or set both to `null` | Use `targeted` with the applicable route preset when present. Otherwise use `full_downstream`. |
| `targeted` or a non-null list without a scope | Invalidate only the endpoints and selected steps. An omitted list uses the preset. An empty list selects only the endpoints if the preset permits it. |
| `full_downstream` | Invalidate the target and all descendants. A non-empty list returns 422. |

A targeted response lists `recheck_steps` in frozen route order, matching the terminal's `recheck_step_labels` even when step numbers decrease. For example, a repair at 60 with a preset of `[80,120]` and retest at 120 returns `[60,80,120]`. Other completed operations retain their original pass, test, inspection and IPQC cycles. A failed ordinary retest reopens the same set. Full and legacy tickets return `full_downstream` and `null`. In either mode the target must have a valid finished pass before downstream testing, IPQC or hold clearance, including at an `any` join.

For `POST /rework/authorize-retest/signature` and `POST /rework/authorize-retest`, send the same `RetestInput` using the failed test number in `step`. The frozen disposition supplies the target. The signature binds the resolved scope and step set. Changing either requires a new challenge. For `direct_retest`, omit both scope fields. Explicit `full_downstream` or a selection containing another step returns 422.

`GET /fqc-queue?unit_id=` includes `route.edges:RouteEdge[]`, `route.steps[].completed`, `route.steps[].is_packing` and the resolved `RecheckResult` fields on each entry in `reworks`. For `POST /fqc/reject`, select completed, non-packing descendants of `target_step`. Without `retest_step`, the last selected operation in route order becomes the endpoint. An empty targeted list reopens only the target. An explicit endpoint limits choices to its path. The FQC hold remains until all selected branches have finished, then the unit returns to the FQC queue for a new signature.

The default rework limit is three records per card. Zero disables the limit. When opening another rework would exceed it, the API returns 422 `MAX_REWORK_LIMIT_REACHED` and `max_rework_count`. Ask for `max_rework_override_reason` and resubmit with the reason. The service records the actor and the reason. This also applies to a new rework opened from a bad-part hold, retest authorization or FQC rejection.

Claim requires a physical rescan in `scanned_unit`. For both `POST /scrap` and `POST /scrap/replacement`, the server resolves the work order from `serial` or `unit_id` when `order_id` is omitted. A supplied order must match the unit. Replacement requires an approved scrap decision.

Use the traveler material's `id` as `binding_id` for `POST /salvage`. Omit `part` for approval, then submit the scanned part barcode as `part` to record removal. After removal, request a signature and submit the decision at the matching release or reject path using the same binding ID. Release takes the selected bin `code` as `location` and creates lot `REC-{recovery.id}`. Rejection requires only a reason and credentials.

`GET /api/mes/v1/quality/bad-parts` returns `meta.quarantine_bins` on every page, ordered by bin code. Both the active quarantine bin and its active raw-material or mixed warehouse must belong to the current tenant. The array is empty when no bins qualify.

Load `/bad-parts/options` first, select a work order, then supply `work_order_id` and `unit_id` to narrow the installed components. An optional `step` further filters the selection. Register an installed component or the material and revision from the locked BOM. For an unboxing defect, select the signed lot and omit the unit, component and hold request. This creates a cardless record with `serial_unit_id = null`. It has no unit reinstallation or reinspection.

Both the quality and terminal options report the lot-wide `serial_deficit` for serial-tracked materials and `null` for other materials. A zero deficit means the available registered part SNs cover the outstanding binding quantity.

A case accepts JPEG, PNG and WebP photos up to 10 MB each, with 30 uploads per minute. Follow `download_url` for the protected image. The uploader, an administrator, a supervisor or a quality user can delete evidence for an accessible case.

Scan the quarantine bin before replacement or disposal. An authorized quality user or supervisor can record one disposition for a quarantined, uncancelled part. `reinspected_ok` records the stock return. Disposition closes a cardless case unless replenishment is pending. An associated unit still requires its own repair and verification. Only `registered`, `quarantined` and `reissue_requested` cases without a disposition can be cancelled. Settle outstanding emergency material before cancellation.

A closed unboxing case with `scrapped` or `returned_to_supplier` disposition can still request an emergency voucher. The case keeps its disposition and moves to `reissue_requested` until full line receipt closes it again. Cancelling the unissued voucher restores the original disposition actor and time as the case closure. An unboxing case with `reinspected_ok` cannot request a new voucher.

The default `replacement_source_mode` is `emergency_voucher` and requires `reissued` after warehouse issue and line receipt. Choose `lineside_pool` to use signed line stock in `quarantined`, `reissue_requested` or `reissued`. A line-stock replacement can receive a follow-up emergency voucher even when `reinstalled` or `closed`. For either source, select distinct IDs from `candidate_replacement_bindings` or submit newly scanned lots, up to 50 entries in one group. The candidates are installed on the same unit and step after `replacement_binding_after_id`. The service checks signed quantities and prior use. Linking existing bindings avoids duplicate consumption.

For a `reinstalled` case, submit exactly one evidence field using the selected option's `type` as the key and its `id` as the value. When `eligible_close_evidences` is empty, Quality can enter an evidence ID. If `close_ipqc_step_no` is an integer, Quality can also record a passing inline IPQC inspection using that number as `step` for the affected unit. It defaults to the case step for an eligible case without rework and uses the closed rework's `test_step` otherwise. It is `null` when inline IPQC cannot close the case, including open rework, rework linked to an inspection hold, or rework requiring a device test. Refresh the case to obtain eligible evidence before closing. FQC rejection sends the unit back to a completed non-packing step with a reason.

Rework invalidates affected passes and advances the applicable cycle. Retest must be recorded against that cycle and pinned policy, with accepted passing results to close. Scrap records its approval reference and signed salvage records the recovered quantity into a linked lot only after inspection. FQC challenge is valid for 120 seconds and binds actor, session, unit, release and checks. Require the FQC permission, permanent line access, all frozen checks and independent reauthentication with PIN or password before recording the FQC signature. Replaying the same successfully committed challenge returns the existing result. [Rework and FQC](../backend/app/Services/Execution/UnitQualityService.php) · [Signature service](../backend/app/Services/Execution/UnitQualitySignature.php) · [Configured retest](../backend/app/Services/Execution/QualityDispositionService.php) · [Salvage](../backend/app/Services/Quality/ComponentRecoveryService.php) · [Scrap registration](../backend/app/Services/Execution/WorkOrderPlanService.php)

## Logistics and trace

### Shipping

| Method | Path relative to `/api/mes/v1/shipping` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/dispatch-scan` | `{barcode:S(128),sales_order?:S(80)}` · lookup only | `{unit_type:ContainerType,identifier:string,rows:DispatchRow[]}` |
| GET | `/shipments` | `List & {status?:ShipmentState,sales_order?:S(80),q?:S(120),transport_mode?:TransportMode}` | `Page<Shipment>` |
| POST | `/shipments` | `{shipment_no?:ShipmentCode,sales_order:S(80),rows:{line:S(100),serial:S(128)}[]} & Partial<Logistics>` | `Shipment` · 201 |
| GET | `/shipments/{id}` | — | `Shipment & {recent_scans:LoadEvent[],issue_documents?:IssueDocument[]}` |
| PATCH | `/shipments/{id}/logistics` | `Partial<Logistics>` · at least one field | `Shipment & {issue_documents?:IssueDocument[]}` |
| POST | `/shipments/{id}/scan` | `{code:S(128),workstation_id?:Id}` | `LoadReceipt` |
| POST | `/shipments/{id}/items/{item}/unload` | `Key`, `{workstation_id?:Id}` | `LoadReceipt` |
| POST | `/shipments/{id}/confirm` | `{short_reason?:S(1000)}` | `{shipment:Shipment,packing_list:PackingList,issue_documents?:IssueDocument[]}` |
| POST | `/shipments/{id}/cancel` | — | `Shipment` |

```text
ContainerType = "carton"|"pallet"
ShipmentCode = S(64) matching ^[A-Za-z0-9][A-Za-z0-9_./-]*$
DispatchRow = {serial:string,choices:{order_no:string,line_no:string,customer_code:string|null,remaining_qty:Count}[]}
ShipmentState = "planned"|"loading"|"confirmed"|"cancelled"
TransportMode = "dedicated"|"ltl"|"express"|"self_pickup"
Logistics = {transport_mode:TransportMode|null,carrier:S(255)|null,vehicle_no:S(64)|null,
             driver_name:S(100)|null,driver_phone:S(64)|null,erp_outbound_no:S(128)|null,notes:S(2000)|null}
IssueDocument = {document_no:string,posted_at:Time}
Shipment = Logistics & {id:Id,shipment_no:string,sales_order:string,status:ShipmentState,items:ShipmentItem[],
            totals:LoadTotals,confirmed_at:Time|null,erp_reference:string|null}
ShipmentItem = {id:Id,unit_type:ContainerType,identifier:string,unit_count:Count,
                loaded_at:Time|null,loaded_by:ActorRef|null}
LoadTotals = {expected:Count,loaded:Count,missing:Count}
LoadEvent = {id:Id,shipment_id:Id,user_id:Id,scanned_code:string,unit_type:ContainerType|null,
             result:"loaded"|"duplicate"|"unexpected"|"unknown"|"blocked"|"removed",
             message:string|null,shipment_item_id:Id|null,scanned_at:Time}
LoadReceipt = {scan:LoadEvent,item:ShipmentItem|null,status:ShipmentState,totals:LoadTotals}
PackingList = {shipment_no:string|null,carton:string|null,pallet:string|null,
               items:{serial:string,product_code:string,carton:string|null,pallet:string|null,
                      sales_line:string|null}[],document_url:URL|null}
```

Shipping is a single page with two explicit steps. Scan sealed stock, resolve sales lines and create a shipment, then scan loading items and confirm within the same page. Only a visible, eligible packed unit with final SN and posted finished-goods receipt can be dispatched. Revalidate all rows, sales-line balance and complete container contents at create, up to 500 serial rows. Default shipment numbers use `MES-` plus a ULID. Loading writes one scan verdict and totals. A recognized scan with `duplicate`, `unexpected`, `unknown` or `blocked` is a recorded 200 outcome without a load change. An impossible transition gives 409. Unload removes a load marker before confirmation. Confirm requires the shipment policy, closed eligible containers and the authorized short-load reason when applicable. It freezes the manifest, stamps shipped units and posts the finished-goods issue once in the same transaction. [Sales dispatch](../backend/app/Services/Execution/SalesDispatchService.php) · [Loading service](../backend/app/Services/Logistics/ShipmentLoadingService.php) · [Scan presenter](../backend/app/Http/Controllers/Concerns/RespondsWithShipmentScans.php)

`GET /api/mes/v1/shipping/shipments` searches shipment number, ERP sales reference, carrier, vehicle number, driver name and ERP outbound number with `q`. The optional `transport_mode` filter selects one mode. `POST /api/mes/v1/shipping/shipments` accepts the seven optional logistics fields at the top level. Omit blank fields on creation. Reuse the shipment number only for an unchanged retry, including logistics.

`PATCH /api/mes/v1/shipping/shipments/{id}/logistics` updates logistics for planned, loading and confirmed shipments. Cancelled shipments reject changes. Omit a field to keep its value or send `null` to clear it. Updating logistics preserves loading history and posted inventory. The response includes issue documents when the caller has permission to view them.

### Internal genealogy and After-Sales

| Method | Path relative to `/api/mes/v1` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/trace/search` | `{q:S(255),type?:TraceType}` · omit `type` for automatic detection | `InternalTrace` |
| GET | `/trace/inspection-evidence/{evidence}` | — | `application/octet-stream` · original inspection photo bytes |
| GET | `/after-sales/unit` | `{serial:S(128)}` · shipped final SN | `ShippedTrace` |
| GET | `/after-sales/evidence/{test}` | `{serial:S(128)}` · shipped final SN owning the test | stored media type, original files as attachments |
| GET | `/after-sales/inspection-evidence/{id}` | `{serial:S(128)}` · shipped final SN owning the inspection | `application/octet-stream` · original inspection photo bytes |
| GET | `/after-sales/packing-list` | `{serial:S(128)}` · shipped final SN | `application/pdf` |

```text
GenealogyNode = {binding:BindingRef|null,kind:"unit"|"material"|"preassembly",identifier:string,
                 component_serial:string|null,material:CodeRef|null,revision:string|null,
                 lot_number:string|null,supplier_lot:string|null,quantity:Qty,bound_at:Time|null,
                 unbound_at:Time|null,children:GenealogyNode[]}
TraceInspection = {id:Id,unit_serial:string,step:Id,cycle:Id,result:"ok"|"ng",recorded_at:Time,
                   fields:{id:KeyId,label:string,value:number|boolean|string|null,unit:string|null}[],photos:SheetPhoto[]}
TraceShipment = Logistics & {shipment_no:string,status:ShipmentState,erp_reference:string|null,confirmed_at:Time|null,
                             sales_order_ref:string|null,sales_order_line:string|null,customer_name:string|null,
                             receipt_document_no:string|null,issue_document_no:string|null}
TraceType = "serial"|"unit"|"lot"|"component_sn"|"component"|"part_sn"|"work_order"|"wo"|"order"|"pallet"|"preassembly"
TraceUnit = Unit & {serial_no:string|null}
TraceMaterial = {id:Id|string,parent:string|null,identifier:string,component_serial:string|null,component_sn:string|null,
                 captured_tracking_type?:TrackingType|null,step_no:Id|null,step_name:string|null,uom:string|null,
                 is_subassembly:boolean,child_order_no:string|null,child_consumable_count:Count,
                 material:string|null,name:string|null,lot_number:string|null,supplier_lot:string|null,quantity:string|number,
                 bound_at:Time|null,unbound_at:Time|null,removed:boolean,detached:boolean,children?:TraceMaterial[]}
TraceTransfer = {transfer_id:Id,step_no:Id|null,supply_mode:SupplyMode,qty_issued:number,qty_received:number,qty_returned:number}
InternalIssueFields = {voucher_no:string,issued_by_name:string|null,signed_by_name:string|null}
OrderConsumableBatch = TraceTransfer & {material_id:Id,material_code:string,material_name:string,uom:string,
                        lot_id:Id,lot_number:string,supplier_lot:string|null,net_qty:number,signed_at:Time}
SerialTrace = {type:"serial",unit:TraceUnit & {product_code:string|null,product_name:string|null,product_kind:ProductKind|null,
               revision_code:string|null},aliases:string[],materials:TraceMaterial[],material_tree:TraceMaterial[],
               semi_finished_stock:{warehouse_code:string,warehouse_name:string,bin_code:string,bin_name:string,
                                    lot_number:string,document_no:string,received_at:Time}|null,
               installed_in:{unit_id:Id,serial_no:string,work_order_id:Id,order_no:string,step_no:Id|null,bound_at:Time}|null,
               history:(object & {summary:string})[],shipment:TraceShipment|null,
               order_consumable_batches:(OrderConsumableBatch & InternalIssueFields)[],process_inspections:object,
               packing:{carton_id:Id|null,pallet_id:Id|null,packed_at:Time|null}}
ShippedTrace = {serial:string,order:string|null,product:string|null,product_revision:string|null,shipped_at:Time,
                materials:TraceMaterial[],material_tree:TraceMaterial[],order_consumable_batches:OrderConsumableBatch[],
                process_inspections:object,tests:TestRun[],reworks:Rework[],bad_part_cases:object[],packing:object,
                shipment:TraceShipment|null,packing_list_available:boolean,packing_list_url:URL|null}
TraceBinding = {binding_id:Id,identifier:string,unit:TraceUnit,quantity:BomQuantity,captured_tracking_type:TrackingType|null,
                bound_at:Time|null,unbound_at:Time|null}
LotOrderIssue = TraceTransfer & InternalIssueFields & {work_order_id:Id,order_no:string,order_status:OrderStatus,
                product_code:string|null,product_name:string|null,signed_at:Time|null,unit_count:Count}
LotTrace = {type:"lot",lot:{id:Id,lot_number:string,supplier_lot_no:string|null,status:string,material_id:Id,
            material_code:string|null,material_name:string|null,tracking_type:TrackingType|null},active_stop:object|null,
            where_used:TraceBinding[],order_issues:LotOrderIssue[],order_units:(TraceUnit & {order_no:string|null})[]}
ComponentTrace = {type:"component_sn",component:{identifier:string,material_id:Id|null,material_code:string|null,
                  material_name:string|null,tracking_type:TrackingType|null,captured_tracking_type:TrackingType|null,
                  material_tracking_type:TrackingType|null,lot_id:Id|null,lot_number:string|null,
                  supplier_lot:string|null,status:"bound"|"unbound"|"received_unbound"},
                  bindings:(TraceBinding & {order_no:string|null,step_no:Id|null,workstation_name:string|null,
                            bound_by_name:string|null,removed:boolean,unbind_reason:string|null})[]}
InternalTrace = SerialTrace | LotTrace | ComponentTrace | {type:"work_order",order:object,units:TraceUnit[]} |
                {type:"pallet",pallet:object,units:TraceUnit[]} | {type:"preassembly",part:object,bindings:object[]}
```

`GET /api/mes/v1/trace/search` with `type=serial` returns the unit's non-cancelled shipment, including logistics, under `data.shipment`. `GET /api/mes/v1/after-sales/unit` exposes the same fields for confirmed shipments only. The object is `null` when no matching shipment is available.

Internal lookup requires `view work orders` and applies tenant and production-line visibility. The `After Sales` role receives 403 from `/trace/search` even with that permission. Unknown targets, foreign targets and lots or components used only on inaccessible lines return 404. The response always uses the canonical type. `unit` maps to `serial`, `component` and `part_sn` map to `component_sn`, and `wo` and `order` map to `work_order`. Automatic detection tries `serial`, `lot`, `component_sn`, `work_order`, `pallet` and `preassembly` in that order. A batch code stored as a binding identifier therefore resolves to its lot first.

For a stocked subassembly, `material_tree[].children` follows its original SN down to the installed components and their lots. Internal MES opens a manufactured subassembly with `type=serial` and a purchased component with `type=component_sn`. Step names use the release pinned to the parent at each level. For an order outside the viewer’s line scope, the parent still shows the directly installed SN, with no link, child order details or descendants. The child count covers signed consumable transfers from the source order. Only an active installation on a visible parent order returns `installed_in`. A reversed receipt clears `semi_finished_stock`. After-Sales displays the SN as plain text.

**Unit lookup.** An internal serial query accepts a final SN, PSN or trace alias. Both internal and shipped-unit responses keep actual installations in `materials` and expose `order_consumable_batches` separately as order-level reference data. Entries come from signed transfers with posted stock documents, uncancelled vouchers and a `factory_consumable` mode or consumable flag. Missing orders and orders without such receipts yield `[]`. Transfer quantities are JSON numbers. Received quantity includes supplements. `net_qty = round(max(0, qty_received - qty_returned), 4)`. A shortage write-off covers quantities never received, so it does not reduce `net_qty`. Only internal batches include `voucher_no`, `issued_by_name` and `signed_by_name`. The shipped view omits all three fields and shows lot numbers as plain text.

**Lot lookup.** Search first checks the exact lot number and then ignores case and spaces. Historical lines with `is_consumable:true` and an empty or default binding mode use `factory_consumable`. `where_used` contains up to 1,000 visible per-unit bindings with the exact `identifier` and removal times. `order_issues` lists posted issues on visible orders in transfer order, excluding cancelled vouchers. Pending receipts have `signed_at:null` and zero received quantity. `unit_count` counts units on the order. `order_units` lists up to 500 additional visible units from signed issues where the mode is `factory_consumable` or `where_used` is empty. It excludes units already shown in `where_used`. These order associations alone cannot establish which unit used the lot.

**Capture history.** Each binding records `captured_tracking_type` at installation. Lot usage, component bindings, unit materials and the material tree retain it after master edits or removal. Legacy bindings are backfilled from the component serial link, then the lot link, otherwise `none`. On a component lookup, `material_tracking_type` is the current master value and `tracking_type` uses the selected binding's captured value. A received part with no binding returns `captured_tracking_type:null` and falls back to the master for `tracking_type`.

**Component lookup.** `type=component_sn` matches the binding identifier or the component unit's SN or PSN. `bindings` returns up to 1,000 recent visible installations, removals and reinstallations in binding order. Component details use the most recent active binding, falling back to the latest removal. Any active visible binding gives `bound`. A history containing only removed bindings gives `unbound`. A tenant-owned, received part without a work order or any binding returns `received_unbound`, its receipt lot when available and `bindings:[]`. A hidden binding or a receipt lot used exclusively on inaccessible lines prevents this fallback.

After-Sales requires `trace.after-sales`, accepts the normalized final SN of a shipped unit, and exposes only that unit and its related trace. The packing list is scoped to that unit and its containers and excludes unrelated shipment lines and customer data. The nested `material_tree` follows preassembly source units and preserves detached and replaced edges with timestamps. Traverse evidence only for authorized related nodes, track unit IDs on each ancestry path and terminate cycles without dropping their edge. Include recorded inspection values and signed photos, parsed test measurements and authorized downloads of originals, rework and packing. Legacy records may have empty lists and null fields. Recheck access on every evidence request and verify stored original digests before streaming. [Trace API](../backend/app/Http/Controllers/Api/Mes/Execution/TraceController.php) · [Shipped-unit genealogy](../backend/app/Services/Traceability/ShippedUnitTrace.php) · [Original download](../backend/app/Http/Controllers/Web/AfterSalesTraceController.php)

## Wallboard, staffing and shift-time reports

| Method | Path relative to `/api/mes/v1` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/wallboard` | `{line_id?:Id,business_date?:Date,shift_id?:Id}` | `Wallboard` |
| GET | `/wallboard/staffing` | `List & {line_id?:Id,business_date?:Date,shift_id?:Id}` | `Page<Staffing>` |
| PUT | `/wallboard/staffing` | `Key`, `{entry:StaffingRow,version?:Count}` · provide version for an existing row | `Staffing` · 201 on creation, 200 on update |
| POST | `/wallboard/staffing/import-preview` | `StaffingImport` JSON, with canonical or alias keys | `{token:Token,expires_at:Time,rows:StaffingPreview[],can_import:boolean}` |
| POST | `/wallboard/staffing/import` | `Key`, `{token:Token}` | `{inserted:Count,updated:Count,unchanged:Count,rows:Staffing[]}` |
| GET | `/wallboard/staffing/export-template` | `{locale?:"zh-CN"\|"en"}` · defaults to `en` | downloadable `application/json` containing `StaffingImport` in the selected key language |
| GET | `/reports/shift-time` | `{line_id:Id,business_date:Date,shift_id?:Id}` | `ShiftTimeReport` |
| GET | `/reports/shift-time/export` | `{line_id:Id,business_date?:Date,date?:Date,shift_id?:Id,shift?:S(64),format?:"xlsx"\|"csv"}` | XLSX workbook (`班次汇总`, `人员工时汇总`, `扫码工时段明细`) by default. UTF-8 BOM CSV exports only `扫码工时段明细`. |
| POST | `/reports/shift-time/corrections` | `TimeCorrectionInput` | `TimeCorrection` · 201 |
| POST | `/reports/shift-time/corrections/{id}/approve` | `{note?:S(1000)}` | `TimeCorrection` |
| POST | `/reports/shift-time/corrections/{id}/reject` | `{note:S(1000)}` · required rejection reason | `TimeCorrection` · Rejection leaves the original time segment unchanged. |

For the shift-time report and its export, provide exactly one of `business_date` or its alias `date`. To filter by shift, supply either `shift_id` or the shift name in `shift`. Supplying both filters returns 422.

```text
ShiftRef = {id:Id,name:string,start:Time,end:Time,business_date:Date}
Staffing = StaffingRow & {id:Id,line_id:Id,shift_id:Id,version:Count,updated_at:Time,updated_by:ActorRef}
StaffingPreview = {row:Id,entry:StaffingRow|null,line_id:Id|null,shift_id:Id|null,
                   action:"insert"|"update"|"unchanged"|"error",errors:Record<string,string[]>}
Wallboard = {as_of:Time,business_date:Date,lines:WallboardLine[]}
WallboardLine = {line:CodeRef,shift:ShiftRef|null,planned_qty:Count,completed_qty:Count,open_holds:Count,
                 state:string,staffing:Staffing|null,crew_multiplier:number,stations:{id:Id,code:string,state:string}[]}
ShiftTimeReport = {line:CodeRef,business_date:Date,shifts:ShiftTime[],issues:TimeAlert[],holds:TimeAlert[],
                   recorded_man_hours:number,crew_adjusted_man_hours:number,pending_corrections:TimeCorrection[]}
ShiftTime = {shift:ShiftRef,crew_multiplier:number,staffing_id:Id|null,staffing_version:Count|null,
             completed_steps:Count,completed_units:Count,pending:Count,workers:TimeTotal[],equipment:TimeTotal[],
             segments:TimeSegment[],labor_seconds:Count,crew_adjusted_labor_seconds:Count,
             recorded_man_hours:number,crew_adjusted_man_hours:number}
TimeTotal = {id:Id,label:string|null,seconds:Count}
TimeSegment = {id:Id,pass_id:Id,user_id:Id|null,station_id:Id,user_name:string|null,workstation_code:string|null,
               order_no:string,work_order_no:string,serial_no:string|null,psn:string|null,step:Id,cycle:Id,
               started_at:Time,ended_at:Time|null,source:string,end_reason:string|null,state:"active"|"missing_end"|"closed"}
TimeCorrectionInput = ({serial:S(128)} | {serial_unit_id:Id}) & {pass_id:Id,segment_id?:Id|null,
                       kind:"person"|"equipment",user_id?:Id|null,started_at:Time,ended_at:Time,reason:S(1000)}
TimeCorrection = {id:Id,pass_id:Id,workstation_id:Id,user_id:Id|null,segment_id:Id|null,requested_by:Id,
                  requested_by_name:string|null,user_name:string|null,work_order_no:string,serial_no:string|null,workstation_code:string|null,
                  state:string,reason:string,started_at:Time,ended_at:Time,reviewed_by:Id|null,
                  reviewed_at:Time|null,review_note:string|null}
TimeAlert = {id:Id,order:string|null,reason:string,state:string,started_at:Time,ended_at:Time|null}
```

To correct a reported segment, copy `shifts[].segments[].pass_id` into `pass_id` and the segment's `id` into `segment_id`. Use `serial_no` or the fallback `psn` for `serial`. Omit `user_id` for equipment time. A supervisor other than the requester and the affected worker must approve or reject the correction. Repeating the same decision returns the recorded outcome. An opposite decision returns `409 STATE_CONFLICT`. [Shift-time controller](../backend/app/Http/Controllers/Api/Mes/Core/ShiftReportController.php)

Require existing line visibility for the display and `execution.supervise` for staffing writes. Resolve the shift occurrence in the plant time zone. The `business_date` is the start date even for a shift that ends after midnight. Version staffing by tenant, business date, line and shift. Preview verifies line and shift codes, resolves only available occurrences, rejects duplicate keys and binds the normalized rows and current revisions to actor, tenant and expiry for 30 minutes. Confirm applies all rows atomically or returns `STALE_PREVIEW` if any row changed. The report uses the staffing value for the reported occurrence with default `crew_multiplier=1` when absent. Include the staffing version in the report. `labor_seconds` sums closed, de-overlapped intervals per worker. `crew_adjusted_labor_seconds` is `labor_seconds × crew_multiplier` rounded half up to whole seconds. Leave raw person totals, equipment time, timestamps and production counts intact. Existing time corrections and exclusions for superseded segments still apply. [Plant overview](../backend/app/Services/Dashboard/PlantOverviewService.php) · [Shift board](../backend/app/Http/Controllers/Web/Production/ShiftBoardController.php) · [Shift report](../backend/app/Services/Execution/ProductionShiftReport.php) · [Production time windows](../backend/app/Services/Execution/ProductionTimeService.php)

## Settings

| Method | Path relative to `/api/mes/v1/settings` | Request | Response data |
| --- | --- | --- | --- |
| GET | `/terminals` | `TerminalFilters` | `TerminalRoster` |
| GET | `/station-terminals` | `List & TerminalFilters` | `Page<TerminalBinding>` with top-level `TerminalRoster` keys |
| POST | `/terminals/{station}/bind` or `/station-terminals/{station}/bind` | `{replace?:boolean,label?:S(80)\|null,replace_terminal_id?:Id\|null}` | `TerminalBindResult` |
| DELETE | `/terminals/{station}/binding` or `/station-terminals/{station}/binding` | `{terminal_id?:Id\|null}` | `TerminalBinding` |
| DELETE | `/terminals/bindings/{terminal}` | — | `{id:Id,workstation_id:Id,label:string\|null}` |
| GET | `/user-badges` | `List & {assigned?:boolean}` | `Page<BadgeAssignment>` |
| POST | `/user-badges/{user}` | `{badge_code:ScanCode}` or `{generate:true}` | `{assignment:BadgeAssignment,generated_code:string\|null}` |
| DELETE | `/user-badges/{user}` | — | `BadgeAssignment` |
| GET | `/users` | `List & {access_mode?:AccessMode,account_type?:AccountType,role?:S(100),line_id?:Id}` | `Page<ManagedUser>` |
| POST | `/users` | `UserInput` | `ManagedUser` · 201 |
| POST | `/users/batch` | `BatchUserInput` | `{created_count:Count,users:ManagedUser[]}` · 201 |
| GET | `/users/{id}` | — | `ManagedUser` |
| PUT, PATCH | `/users/{id}` | `Patch<UserProfile> & {password?:S(512),workbench_login_enabled?:boolean}` | `ManagedUser` |
| PUT | `/users/{id}/roles` | `{role_ids:Id[]}` | `ManagedUser` |
| GET | `/roles` | `List` | `Page<Role>` |
| GET | `/people` | — | `PersonRef[]` |
| GET | `/qualifications` | `{workstation_id?:Id,user_id?:Id,line_id?:Id}` | `Qualifications` |
| POST | `/qualifications` | `{user_id:Id,workstation_id:Id,valid_until:Date,approve_critical?:boolean}` | `StationQualification & {created_at:string\|null}` |
| POST | `/qualifications/{qualification}/approve` | — | `StationQualification & {created_at:string\|null}` |
| DELETE | `/qualifications/{qualification}` | — | `{id:Id}` |
| GET | `/crafts` | — | `{items:Craft[]}` |
| POST | `/crafts` | `CraftInput` | `Craft` · 201 |
| PUT, PATCH | `/crafts/{craft}` | `CraftInput` | `Craft` |
| DELETE | `/crafts/{craft}` | — | `{id:Id}` |
| GET | `/user-crafts` | `{q?:S(120),user_id?:Id,line_id?:Id,craft_id?:Id}` | `UserCraftRoster` |
| PUT | `/user-crafts/{user}` | `{craft_ids:Id[]}` | `UserCrafts` |
| POST | `/user-crafts/batch` | `{mode:"add"\|"replace"\|"remove",user_ids:Id[],craft_ids?:Id[],capability_pack_ids?:Id[]}` | `{updated_count:Count,items:UserCrafts[]}` |
| GET | `/capability-packs` | `{active_only?:boolean}` | `{items:CapabilityPack[],roles:RoleRef[],crafts:CraftOption[]}` |
| POST | `/capability-packs` | `CapabilityPackInput` | `CapabilityPack` · 201 |
| PUT, PATCH | `/capability-packs/{pack}` | `Patch<CapabilityPackInput>` | `CapabilityPack` |
| DELETE | `/capability-packs/{pack}` | — | `{id:Id}` |
| GET | `/shifts` | `List & {scope?:"all"\|"global"\|"line",line_id?:Id,is_active?:boolean}` | `Page<ShiftSetting>` with `ShiftMeta` in `meta` |
| POST | `/shifts` | `ShiftInput` | `ShiftSetting` · 201 |
| PUT, PATCH | `/shifts/{shift}` | `Patch<ShiftInput>` | `ShiftSetting` |
| POST | `/shifts/{shift}/toggle-active` | — | `ShiftSetting` |
| DELETE | `/shifts/{shift}` | — | `{id:Id,deleted:true}` |
| GET | `/label-templates` | `List & {type?:LabelType,is_active?:boolean}` | `Page<Label>` |
| GET | `/label-templates/options` | — | `LabelOptions` |
| POST | `/label-templates/preview-draft` | `LabelDraft` | `application/pdf` |
| POST | `/label-templates` | `LabelInput` | `Label` · 201 |
| PUT, PATCH | `/label-templates/{labelTemplate}` | `LabelInput` | `Label` |
| POST | `/label-templates/{labelTemplate}/default` | — | `Label` |
| GET | `/label-templates/{labelTemplate}/preview` | — | `application/pdf` |
| DELETE | `/label-templates/{labelTemplate}` | — | `{id:Id,deleted:true}` |
| GET | `/lot-sequences` | `List & {purpose?:LotPurpose,product_type_id?:Id,material_id?:Id,scope?:"all"\|"global"\|"product"\|"material"}` | `Page<LotSequence>` |
| GET | `/lot-sequences/options` | — | `LotSequenceOptions` |
| POST | `/lot-sequences/preview` | `LotSequenceFormat & {project_code?:S(100)\|null}` | `{preview:string}` |
| POST | `/lot-sequences` | `LotSequenceInput` | `LotSequence` · 201 |
| PUT, PATCH | `/lot-sequences/{lotSequence}` | `Patch<LotSequenceInput>` | `LotSequence` |
| DELETE | `/lot-sequences/{lotSequence}` | — | `{id:Id,deleted:true}` |
| GET | `/erp-sync/status` | — | `SettingsErpSync` |
| GET | `/erp-sync` | — | `SettingsErpSync` (alias) |
| POST | `/erp-sync/trigger` | `{source?:ErpSyncScope}` | `ErpSyncRun` |
| GET | `/erp-sync/jobs/{run}` | — | `ErpSyncRun` including `summary` and `error_samples` |
| GET | `/audit-logs` | `List & {entity_type?:S(100),entity_id?:Id,user_id?:Id,action?:AuditAction,start_date?:Date,end_date?:Date}` | `Page<AuditEntry>` |
| GET | `/trash` | `{type?:S(100)\|null,q?:S(120)\|null}` | `TrashList` |
| POST | `/trash/{type}/{id}/restore` | — | `{type:string,id:Id}` with top-level `message` |
| GET | `/two-factor` | — | `TwoFactorStatus` |
| POST | `/two-factor/setup` | — | `{secret:string,otpauth_url:string}` |
| POST | `/two-factor/confirm` | `{code:string}` · six digits | `{enabled:true,confirmed_at:Time,recovery_codes:string[]}` |
| POST | `/two-factor/recovery-codes` | `{current_password:S(512)}` | `{recovery_codes:string[],recovery_codes_remaining:Count}` |
| DELETE | `/two-factor` | `{current_password:S(512)}` | `{enabled:false,confirmed_at:null,recovery_codes_remaining:0}` |

```text
TerminalFilters = {q?:S(120),line_id?:Id,bound?:boolean}
TerminalRoster = {lines:CodeRef[],stations:TerminalBinding[],workers:BadgeAssignment[],
                  this_browser_station:Id|null,this_browser_terminal_id:Id|null}
TerminalStation = Station & {execution_capacity:Count}
TerminalDevice = {id:Id,label:string|null}
TerminalBinding = {station:TerminalStation,bound:boolean,bound_at:Time|null,expires_at:Time|null,
                   active_worker:ActorRef|null,bound_count:Count,terminals:TerminalDeviceBinding[]}
TerminalDeviceBinding = TerminalDevice & {bound_at:Time,expires_at:Time,active_worker:ActorRef|null,is_this_browser:boolean}
TerminalBindResult = {station:TerminalStation,binding:TerminalBinding,terminal:TerminalDevice,
                      terminal_url:"/mes/terminal",redirect:"/mes/terminal"}
BadgeAssignment = {user_id:Id,name:string,username:string,personnel_code:string|null,eligible:boolean,assigned:boolean,
                   can_operate_station:boolean,can_material_sign:boolean,can_countersign:boolean}
AccountType = "user"|"workstation"
AccessMode = "workbench"|"workstation"|"badge_only"|"all"
ExecutionGrant = "execution.operate"|"execution.material_sign"|"execution.engineer"|"execution.quality"|
                 "execution.fqc"|"execution.supervise"|"execution.ship"|"execution.device"
WorkbenchPermission = ExecutionGrant|"create work orders"|"edit work orders"|"view work orders"|
                      "receiving.receive"|"receiving.close"|"tab:warehouse"|"warehouse.issue"|"warehouse.inventory"|
                      "inspections.perform"|"inspections.disposition"
UserAssignments = {workstation_id?:Id|null,line_ids?:Id[],force_password_change?:boolean,
                   role_ids?:Id[],roles?:S(100)[],role?:S(100)|null,
                   workbench_permissions?:WorkbenchPermission[],execution_grants?:ExecutionGrant[],permissions?:ExecutionGrant[],
                   craft_ids?:Id[],capability_pack_ids?:Id[]}
UserProfile = UserAssignments & {name:S(255),username:S(50),email?:string|null,account_type:AccountType,worker_id?:Id|null}
UserInput = UserProfile & {password:S(512)}
BatchUserDefaults = UserAssignments & {account_type?:AccountType}
BatchUserRow = BatchUserDefaults & {name:S(255),username:S(50),email?:string|null,password?:string|null}
BatchUserInput = BatchUserDefaults & {default_password?:string|null,users:BatchUserRow[]}
ManagedUser = {id:Id,name:string,username:string,email:string|null,account_type:AccountType,workstation_id:Id|null,
               worker_id:Id|null,line_ids:Id[],lines:CodeRef[],force_password_change:boolean,roles:Role[],
               workbench_login_enabled:boolean,badge_assigned:boolean,workbench_permissions:WorkbenchPermission[],
               effective_permissions:WorkbenchPermission[],execution_grants:ExecutionGrant[],
               craft_ids:Id[],crafts:CraftRef[],last_login_at:Time|null}
Role = {id:Id,name:string,permissions:string[]}
RoleRef = {id:Id,name:string}
PersonRef = ActorRef & {username:string}
WorkstationRef = CodeRef & {line_id:Id,line_code:string|null,line_name:string|null}
Qualification = {id:Id,user_id:Id,assigned_by:Id,approved_by:Id|null,valid_until:Date,updated_at:string|null}
StationQualification = Qualification & {workstation_id:Id}
QualificationNames = {user_name:string,username:string,assigned_by_name:string|null,approved_by_name:string|null}
StationQualificationItem = StationQualification & QualificationNames &
                           {workstation_code:string,workstation_name:string,line_id:Id,line_code:string,line_name:string}
Qualifications = {items:StationQualificationItem[],users:(PersonRef & {line_ids:Id[]})[],workstations:WorkstationRef[],
                  crafts:CraftOption[]}
CraftInput = {name:S(100),description?:S(255)|null}
CraftRef = {id:Id,name:string}
CraftOption = CraftRef & {description:string|null}
Craft = CraftOption & {created_at:string|null,user_count:Count,pack_count:Count}
UserCrafts = {user_id:Id,craft_ids:Id[],crafts:CraftRef[]}
UserCraftRoster = {items:(UserCrafts & {user_name:string,username:string,line_ids:Id[],lines:CodeRef[]})[],
                   users:PersonRef[],lines:CodeRef[],crafts:CraftOption[],packs:CapabilityPack[]}
CapabilityPackInput = CraftInput & {is_active?:boolean,role_ids?:Id[],role_names?:S(100)[],
                                   execution_grants?:ExecutionGrant[],craft_ids?:Id[]}
CapabilityPack = CraftRef & {description:string|null,is_active:boolean,role_ids:Id[],role_names:string[],
                             execution_grants:ExecutionGrant[],craft_ids:Id[],crafts:CraftRef[]}
ShiftInput = {name:S(50),code:S(10),start_time:"HH:mm",end_time:"HH:mm",line_id?:Id|null,
              days_of_week?:integer[]|null,sort_order?:0..32767|null,is_active?:boolean|null}
ShiftSetting = CodeRef & {start_time:"HH:mm",end_time:"HH:mm",days_of_week:integer[],line_id:Id|null,
                          line:CodeRef|null,scope:"global"|"line",is_active:boolean,is_overnight:boolean,
                          sort_order:Count,editable:boolean}
ShiftMeta = {lines:CodeRef[],can_manage:boolean,can_manage_global:boolean}
LabelType = "work_order"|"finished_goods"|"workstation_step"|"pallet"|"serial_unit"|"carton"|"material_lot"
LabelField = "wo_number"|"pallet_no"|"carton_no"|"serial_no"|"psn"|"product"|"quantity"|"barcode"|
             "qr"|"lot"|"material"|"status"|"supplier_lot"|"location"|"prod_date"
LabelLayout = {type:LabelType,size:"100x50"|"80x40"|"62x29"|"100x100"|"150x100",
               barcode_format:"code128"|"code39"|"ean13",fields_config?:Partial<Record<LabelField,boolean>>|null}
LabelDraft = LabelLayout & {name?:S(100)|null}
LabelInput = LabelLayout & {name:S(100),is_default?:boolean,is_active?:boolean}
Label = LabelInput & {id:Id,fields_config:Partial<Record<LabelField,boolean>>,is_default:boolean,is_active:boolean}
LabelOptions = {types:Record<LabelType,string>,sizes:Record<string,string>,barcode_formats:Record<string,string>,
                available_fields:Record<LabelField,string>,fields_by_type:Record<LabelType,LabelField[]>,
                default_fields_by_type:Record<LabelType,Partial<Record<LabelField,boolean>>>,can_manage:boolean}
TrashItem = {type:string,type_label:string,id:Id,label:string,deleted_at:Time,deleted_by:string|null}
TrashList = {items:TrashItem[],counts:Record<string,Count>,type_labels:Record<string,string>,selected_type:string|null}
TwoFactorStatus = {enabled:boolean,confirmed_at:Time|null,recovery_codes_remaining:Count,pending_setup:boolean}
LotPurpose = "unit_serial"|"process_serial"|"lot"|"material_serial"
LotResetPeriod = "none"|"yearly"|"monthly"|"daily"|"hourly"
LotSequenceFormat = {purpose?:LotPurpose|null,product_type_id?:Id|null,material_id?:Id|null,pattern?:S(100)|null,prefix?:S(20)|null,suffix?:S(20)|null,
                     year_prefix?:boolean|null,pad_size?:1..10|null,next_number?:1..999999999999|null}
LotSequenceInput = LotSequenceFormat & {name:S(50),reset_period?:LotResetPeriod|null}
LotSequenceProduct = {id:Id,code:string,name:string}
LotSequenceMaterial = CodeRef & {tracking_type:TrackingType}
LotSequence = {id:Id,name:string,product_type_id:Id|null,product_type:(LotSequenceProduct & {is_active:boolean})|null,
               material_id:Id|null,material:(LotSequenceMaterial & {is_active:boolean})|null,
               purpose:LotPurpose,mode:"pattern"|"simple",pattern:string|null,prefix:string,suffix:string|null,
               year_prefix:boolean,pad_size:integer,next_number:integer,reset_period:LotResetPeriod,
               last_reset_key:string|null,next_preview:string,updated_at:Time|null}
LotSequenceOptions = {products:LotSequenceProduct[],materials:LotSequenceMaterial[],pattern_tokens:{token:string,label:string,example:string}[],
                      purposes:Record<LotPurpose,string>,reset_periods:Record<LotResetPeriod,string>}
SettingsErpSync = ErpSyncStatus & {sources:Record<ErpDomain,SettingsErpSource>}
SettingsErpSource = {snapshot_at:Time|null,condition:"fresh"|"stale"|"missing"|"unavailable"}
AuditAction = "created"|"updated"|"deleted"
AuditEntry = {id:Id,entity_type:string,entity_id:Id,user:ActorRef|null,action:AuditAction,created_at:Time,
              changes:{field:string,before:AuditValue,after:AuditValue}[]}
AuditValue = string|number|boolean|null|AuditValue[]|Record<string,AuditValue>
```

The ERP settings endpoints require Admin and use the caller's tenant. Both status paths return the seven [read-only ERP domains](#scheduled-read-only-erp-sync) keyed by domain, plus `configured`, `auto_sync_enabled`, `interval_minutes`, `max_age_hours`, `last_success_at`, `failed_at`, sanitized `last_error`, `latest_job` and `recent_runs`. The default interval is five minutes. The trigger and job detail endpoints share the warehouse run format. Refresh status after a manual run.

Lot sequence settings require a personal account with the Admin role, `execution.engineer`, or `tab:production`. After Sales accounts and accounts awaiting a password change are denied. Lists and writes are scoped to the caller's tenant or standalone installation. Lists sort by name and ID. Search matches the rule name, pattern, prefix, or a product or material code or name.

`material_serial` generates part SNs. Generation checks the material-specific rule, then the tenant-wide rule, then the built-in daily `MSN-{material_code}-{yymmdd}-{NNNN}` sequence. Set `material_id` to an active serial-tracked material from the options or omit it for the global fallback. Other purposes use `product_type_id`. The two scopes are mutually exclusive. Each purpose allows one rule per target and one global fallback with both IDs null. A pattern must contain exactly one `[seq]` token. Simple mode requires a prefix. Preview renders the supplied counter without saving or applying period resets. Creation defaults to purpose `lot`, 4 digits, counter 1, and no reset. Updates require at least one field. When supplied in an update, purpose, reset period, pad size, next number, and year prefix must be non-null. Updating a counter or changing its reset period initializes the counter for the current period. Deletion is soft and frees the slot. Duplicate rules return 422 with a scope error, or 409 on a database uniqueness conflict. Missing or foreign IDs return 404.

Terminal and badge administration require Admin and tenant-scoped targets. Both terminal GETs filter active workstations on active lines by `line_id`, code or name (`q`), and whether at least one binding is active (`bound`). Use `bound=1` or `bound=0` as query values. `/terminals` returns the full filtered roster in `data`. `/station-terminals` returns a paginated `data` array and `meta`, with `lines`, `stations`, `workers`, `this_browser_station` and `this_browser_terminal_id` at the top level. On that alias, `stations` repeats the current page, while `lines` and `workers` cover the tenant roster. The browser IDs come from the active binding cookie and may refer to a workstation outside the filter or page. Each station lists its unexpired bindings in terminal ID order. The summary fields `bound_at`, `expires_at` and `active_worker` use the browser's binding when present and the first active binding otherwise. The station reports additional capability IDs in `capability_ids` and its primary type in `workstation_type_id`. [Settings controller](../backend/app/Http/Controllers/Api/Mes/Core/SettingsController.php)

Bind from the physical station browser. A browser without an active binding can add a terminal to an already-bound workstation. The label is optional. `replace_terminal_id` explicitly selects a terminal on that workstation to replace. A browser already bound to the target must send `replace:true` to renew its own binding, and any provided `replace_terminal_id` must match its current device. A replacement request with a stale browser cookie and no explicit terminal returns 409. A browser bound to another workstation must be unbound first. Binding conflicts return 409 `STATE_CONFLICT`. A successful bind sets the 90-day `station_terminal` cookie, invalidates the personal login, rotates CSRF and returns `X-CSRF-TOKEN` and the terminal URL. Replacing or unbinding a terminal closes its active badge session. The station binding DELETE unbinds all its terminals when `terminal_id` is omitted or null and only that terminal when given. The terminal ID DELETE unbinds one device. Either DELETE clears the browser cookie when it removes that browser's own active binding. Badge revocation also ends the affected worker's terminal session. Return a generated badge code once over the response and omit raw codes from normal reads and audit. [Binding service](../backend/app/Services/Execution/StationBadgeAccess.php)

The qualifications API preserves the optional direct workstation ledger. Its GET returns records in `items` and tenant-scoped selectors for people, workstations and crafts. Filter records by `user_id`, `workstation_id` or `line_id`. A ledger write records an expiry of today or later. Approval of a current ledger record remains an independent action by an eligible reviewer. Ordinary and critical production use the same station access rule and require neither a ledger entry nor ledger approval. [Qualification request](../backend/app/Http/Requests/Api/Mes/Core/QualificationRequest.php) · [Direct qualification service](../backend/app/Services/Execution/UnitQualityService.php)

Execution requires the command's permission and an enabled workstation on an enabled line in the same tenant. A personal operator account gets station access through permanent line membership or active shift support for commands that explicitly allow it. Admin and Supervisor roles keep permanent access to lines in their tenant. Pending unlinked test reports, FQC and repair require permanent access. When a step specifies `craft_id`, the operator needs that personal craft or a valid legacy craft grant at the station. Personal crafts apply across accessible stations. Steps still enforce the unexpired certifications listed in `required_certifications`. Workstation types continue to resolve route-to-workstation assignments. An idempotent command or scan returns 403 if the caller's authorization stamp changed, including changes to line membership, active shift support, personal crafts or active certifications. [Execution assignment checks](../backend/app/Services/Execution/StationAssignments.php) · [Craft checks](../backend/app/Services/Execution/StationCrafts.php) · [Replay authorization](../backend/app/Http/Requests/Api/Mes/Execution/ExecutionReplayAuthorization.php)

#### Shop-floor workers and workbench access

Paths below are relative to `/api/mes/v1/settings`. The worker roster and worker update endpoints exclude workstation accounts and users with the Admin, Supervisor or After Sales role. All reads, line and skill choices, and writes are scoped to the actor's tenant. Personal supervisors may read the roster, manage skills and certificates, and load skill presets. Provisioning workers, assigning lines and badges, and enabling workbench access require Admin.

| Method | Path | Request and effect |
| --- | --- | --- |
| GET | `/workers` | Filter by `q`, `line_id`, `craft_id`, `badge_status=assigned\|unassigned` and paginate with `page`, `per_page`. Data includes `items`, `lines`, `crafts`, `can_manage_workers`. Rows include `has_pin:boolean`, identity, lines, skills, certificates, badge uses and workbench access. Each active line in `lines` includes `material_signer_count:Count`. |
| POST | `/workers` | Supply `employee_code`, `name`, and at least one active `line_ids` entry. Optional `badge_code` defaults to the employee code. Defaults are `issue_badge=true`, `can_operate_station=true`, `can_material_sign=false`. Optional `craft_ids` grants special skills. Accepts `pin` and `clear_pin`. Returns HTTP 201 with the created roster entry. |
| POST | `/workers/batch` | Create 1–200 workers atomically. Supply common lines and optional common badge, use and skill settings. Use `default_pin` for a shared signing PIN. Rows may override lines, uses, skills, `pin` and `clear_pin`. Validation errors identify the zero-based row, for example `workers.1.badge_code`. Returns HTTP 201 with `created_count` and `items` on success. |
| PATCH | `/workers/{user}` | Edit name, lines, special skills and permitted badge uses. Set `pin` or send `clear_pin:true` to remove it. Retain at least one eligible badge use. |
| POST | `/workers/batch-update` | Apply line and/or skill changes to 1–200 `user_ids` using `line_mode` with `line_ids` or `craft_mode` with `craft_ids`. Modes are `add`, `remove`, `replace`. Supervisors use the existing personnel craft endpoints for skill-only changes. |
| POST | `/workers/{user}/enable-workbench` | Supply a new `password`. Optional `force_password_change` defaults to true. May also set `email`, `role_ids` and `workbench_permissions`. Promotion clears the previous PIN, remember token and personal access tokens. |
| POST | `/crafts/presets` | Load four common special skills. Existing names are skipped. Returns `created`, `skipped` and `items`. |

Worker creation links a Worker to a personal account with workbench login disabled. `pin` and `default_pin` accept a string of 4–8 ASCII digits or null. On creation a non-null `pin` takes precedence over the batch default and `clear_pin:true` clears either value. On PATCH, an omitted or null PIN preserves the existing value unless explicitly cleared. For workbench-enabled accounts, supplying a PIN returns 422. The account holder sets it in 账号安全. Administrators may still revoke it with `clear_pin:true`. The server stores a hash and returns only `has_pin`. Configuring a signing PIN allows inspection signing without enabling workbench access. [Worker provisioning](../backend/app/Services/Execution/WorkerProvisioning.php)

`GET /api/mes/v1/settings/workers` computes `lines[].material_signer_count` independently of roster filters and pagination. It counts distinct eligible line members with an active worker record, a matching assigned badge and direct or role-based `execution.material_sign`. A count of zero triggers a staffing warning. [Worker roster](../backend/app/Services/Execution/WorkerRoster.php)

Disabling workbench login invalidates an existing personal session on its next MES request. Badge-based station sessions and badge signatures use their own authorization checks. Badge issue, rebind and revocation use the existing badge endpoints. Ordinary stations use line membership, while operations with special requirements check skills and valid certificates.

The users list accepts `access_mode=workbench|badge_only|workstation|all` and retains the all-account default when omitted. `GET /api/mes/v1/settings/users` returns `workbench_login_enabled`, `badge_assigned`, directly held `workbench_permissions` and read-only `effective_permissions`. The effective list combines direct and role-based permissions, filters to the workbench catalog, removes duplicates and sorts by name. Personal account writes and batch defaults/rows may select module permissions using `workbench_permissions` as an alternative to the legacy grant fields. PATCH accepts a replacement password and a workbench login flag. Disabling access clears the PIN and revokes personal access tokens. Workstation accounts require password login and cannot receive personal skills or grants. Converting a badge-only person to a workstation requires an initial password. After Sales requires an exclusive role and excludes internal grants.

Crafts, personnel assignments and capability packs are scoped to the caller's tenant or standalone installation. Personal Admin and Supervisor accounts and holders of `execution.supervise` can manage crafts and personnel assignments. `execution.engineer` also allows listing, creating, editing and deleting `/crafts` and loading `/crafts/presets`. Personnel assignments require separate authorization. `execution.quality` grants read access to the catalog. The server audits catalog changes. Admin and holders of `execution.supervise` can list packs. Only Admin may create, update or delete packs. Names are unique per tenant within each catalog. A craft deletion returns 422 while it is referenced by a personal assignment, a pack, a legacy qualification craft, a route version, a standard action version, an operation template or a released order snapshot. Pack deletion removes its craft links. Personal grants already applied to accounts persist. Packs may specify either `role_ids` or `role_names`, with up to 100 distinct entries. Admin is excluded from packs, and a pack containing After Sales must use it as its sole role. [Personnel requests](../backend/app/Http/Requests/Api/Mes/Core/PersonnelCapabilityRequest.php) · [Personnel capability service](../backend/app/Services/Execution/PersonnelCapabilities.php)

The personal craft PUT replaces the account's complete list. The batch endpoint accepts 1–200 distinct personal user IDs and up to 200 distinct craft IDs and 50 distinct active pack IDs. It combines explicit crafts with the selected packs' crafts. `add` grants the selected crafts, `remove` revokes them and `replace` sets the complete list. An empty selection clears assignments in replace mode and returns 422 in add or remove mode. Pack roles and execution grants are applied through user provisioning. A failed batch leaves all assignments intact. Foreign or missing user or catalog targets return 404. Invalid craft or pack selections and workstation account targets return 422. [Personnel capability service](../backend/app/Services/Execution/PersonnelCapabilities.php)

Email may be omitted, null or blank at user creation, including batch creation and the legacy web registration form. The server trims email strings, stores blank addresses as null, and validates nonempty addresses for format, the 255-character limit and uniqueness across non-deleted accounts. A user update preserves email when the field is omitted and clears it when the value is null or blank. Managed users return `email: null` when unset. User and role writes apply the current user-management policy and tenant scope. Workstation accounts require an eligible active workstation and the `Operator` role, with personal execution grants reserved for personal accounts. [User validation](../backend/app/Http/Requests/Api/Mes/Core/SettingsRequest.php) · [Registration validation](../backend/app/Http/Requests/RegisterRequest.php) · [Nullable email migration](../backend/database/migrations/2026_12_11_090200_make_users_email_nullable.php)

`POST /users/batch` is an Admin-only creation request for 1–200 rows. Each row supplies its own `name` and `username` and uses its own password or `default_password`, subject to the configured password rules and 512-character limit. Blank passwords are treated as absent. Common account options can be set at the top level and overridden per row. The defaults are `account_type:"user"` and `force_password_change:true`. A row's role option replaces inherited `role_ids`, `roles` or `role` as a group. Its grant option likewise replaces inherited `execution_grants` or `permissions`. A personal account row that overrides a workstation account default drops the inherited workstation ID. Role lists allow up to 100 entries, and line lists allow up to 1,000 distinct IDs. Duplicate usernames and duplicate nonempty emails within the batch are validation errors. All users, roles, line assignments and direct grants commit in one transaction, with returned users in request order. A failed row rolls back the batch. Row-level validation errors use paths such as `users.0.username` and `users.1.workstation_id`. [Settings request](../backend/app/Http/Requests/Api/Mes/Core/SettingsRequest.php) · [Settings controller](../backend/app/Http/Controllers/Api/Mes/Core/SettingsController.php)

Personal user creation, profile updates and batch provisioning accept up to 200 distinct `craft_ids` and 50 distinct active `capability_pack_ids`. Omitted `craft_ids` preserves the user's current crafts, and a supplied list replaces them before pack crafts are added. Pack roles and direct execution permissions are combined with the user's selected roles and permissions in the same transaction. In a batch, each supplied row list replaces its corresponding default list. Workstation rows ignore inherited craft and pack defaults and return 422 for nonempty explicit selections. Managed user responses include the resulting `craft_ids` and `crafts`. [User validation](../backend/app/Http/Requests/Api/Mes/Core/SettingsRequest.php) · [Settings controller](../backend/app/Http/Controllers/Api/Mes/Core/SettingsController.php)

ERP trigger queues integration work for the authorized tenant and reports state without accepting external acknowledgments. Audit output omits credentials, tokens and other protected values. [Audit API](../backend/app/Http/Controllers/Api/V1/AuditLogController.php)

#### Shift schedules and label templates

These settings require a signed-in personal account outside the After Sales role with no pending password change. Admin or `manage system settings` grants shift management. Supervisor or `execution.supervise` also grants read access. The list searches code and name, returns global shifts and shifts on the caller's lines, and includes active line choices in `meta.lines`. Only the standalone scope may write global shifts. A tenant must supply its own `line_id` on creation. Foreign line and shift IDs return 404.

Use distinct weekdays from Monday (1) to Sunday (7). Omitted days on creation or explicit null select every day. New shifts default to active with sort order 0. PostgreSQL smallint columns limit the sort order to 32767. An earlier end time crosses midnight. Adjacent shifts may share a boundary. Overlapping active shifts in the same coverage, including Sunday into Monday, and duplicate codes return 422. Deletion is soft. [Shift controller](../backend/app/Http/Controllers/Api/Mes/Core/ShiftController.php)

The label list requires Admin. Admin or `manage system settings` grants template writes and draft previews. These managers, Supervisors and holders of `execution.engineer` or `tab:production` may read options and preview saved templates. Both previews stream a private PDF with caching disabled. Draft preview persists nothing. Options contain localized names and the allowed fields and defaults for each type.

Both PUT and PATCH require name, type, size and barcode format. The type cannot change. Use `fields_config` or its alias `fields`. On update, omission preserves the configuration. Null resets it to the type defaults. A supplied map disables omitted switches. A serial-unit template needs a barcode or QR code for terminal printing. Setting a default activates it and clears the previous default in that tenant and type. Disabling, unsetting or deleting the current default requires first choosing another. Deleting the last template of a type returns 422. [Label validation](../backend/app/Http/Requests/Api/Mes/Core/LabelTemplateRequest.php) · [Label controller](../backend/app/Http/Controllers/Api/Mes/Core/LabelTemplateController.php)

#### Trash and personal two-factor authentication

Trash requires a personal Admin account or `manage system settings`. Supervisor, Operator, Workstation and After Sales roles are excluded even with that permission. Use a registry key from `type_labels` as `type`. The list returns up to 100 newest matches across visible types. Search checks the record label and deleting user's name. Counts cover all visible deleted records before filtering, omitting zero counts. Restoration checks ownership and account management rights, and restores eligible descendants in one transaction. Earlier independent deletions remain in the trash. Unknown types, foreign rows and already restored IDs return 404. Unique conflicts return 422 and roll back the restore. [Trash controller](../backend/app/Http/Controllers/Api/Mes/Core/TrashController.php)

Two-factor settings apply only to the signed-in personal account, subject to the same password-change and After Sales restrictions. Setup resumes a pending enrollment for that account in the same session. Confirmation requires the current authenticator code and returns eight single-use recovery codes. Regeneration replaces all previous codes. Only confirmation and regeneration return the plaintext codes. Disabling clears enrollment and recovery codes. Invalid codes, expired setup, wrong passwords and incompatible account states return 422. Setup and confirmation each allow 10 requests per minute. Regeneration and disabling each allow 5. [Two-factor controller](../backend/app/Http/Controllers/Api/Mes/Core/TwoFactorSettingsController.php)

## Canonical JSON Schemas

The action schemas describe `parameters` on `ActionInput`. Version these with the standard action. Frozen actions carry the full canonical parameters so later edits to the library, roles, labels or presentation cannot reinterpret a completed record. Apply the cross-field and state checks following each Draft 2020-12 schema.

### `inspection_sheet`

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "title": "InspectionSheet",
  "type": "object",
  "additionalProperties": false,
  "required": ["schema_version", "fields", "photo_policy", "sign_policy"],
  "properties": {
    "schema_version": {"const": 1},
    "fields": {"type": "array", "minItems": 1, "maxItems": 50, "items": {"$ref": "#/$defs/field"}},
    "photo_policy": {"$ref": "#/$defs/photoPolicy"},
    "sign_policy": {"enum": ["none", "self", "self_and_mutual"]},
    "self_role": {"type": "string", "minLength": 1, "maxLength": 100},
    "mutual_role": {"type": "string", "minLength": 1, "maxLength": 100},
    "mutual_craft": {"type": "integer", "minimum": 1, "maximum": 9007199254740991},
    "mutual_reauth": {"type": "boolean"}
  },
  "allOf": [
    {
      "if": {"properties": {"sign_policy": {"const": "none"}}},
      "then": {"properties": {"self_role": false, "mutual_role": false, "mutual_craft": false, "mutual_reauth": false}}
    },
    {
      "if": {"properties": {"sign_policy": {"const": "self"}}},
      "then": {
        "required": ["self_role"],
        "properties": {"mutual_role": false, "mutual_craft": false, "mutual_reauth": false}
      }
    },
    {
      "if": {"properties": {"sign_policy": {"const": "self_and_mutual"}}},
      "then": {"required": ["self_role", "mutual_role", "mutual_craft", "mutual_reauth"]}
    }
  ],
  "$defs": {
    "photoPolicy": {"enum": ["none", "optional", "required"]},
    "valueString": {"type": "string", "minLength": 1, "maxLength": 1000},
    "valueList": {"type": "array", "minItems": 1, "maxItems": 50, "uniqueItems": true},
    "field": {
      "type": "object",
      "additionalProperties": false,
      "required": ["id", "label", "type", "required"],
      "properties": {
        "id": {"type": "string", "pattern": "^[a-z][a-z0-9_]{0,39}$"},
        "label": {"type": "string", "minLength": 1, "maxLength": 120},
        "type": {"enum": ["numeric", "boolean", "enum", "text"]},
        "unit": {"type": "string", "minLength": 1, "maxLength": 30},
        "min": {"type": "number"},
        "max": {"type": "number"},
        "precision": {"type": "integer", "minimum": 0, "maximum": 6},
        "options": {"$ref": "#/$defs/valueList", "items": {"$ref": "#/$defs/valueString"}},
        "ok_values": {"$ref": "#/$defs/valueList"},
        "required": {"type": "boolean"},
        "photo_policy": {"$ref": "#/$defs/photoPolicy"}
      },
      "allOf": [
        {
          "if": {"properties": {"type": {"const": "numeric"}}},
          "then": {"required": ["precision"], "properties": {"options": false, "ok_values": false}},
          "else": {"properties": {"unit": false, "min": false, "max": false, "precision": false}}
        },
        {
          "if": {"properties": {"type": {"const": "boolean"}}},
          "then": {
            "required": ["ok_values"],
            "properties": {"ok_values": {"items": {"type": "boolean"}}, "options": false}
          }
        },
        {
          "if": {"properties": {"type": {"const": "enum"}}},
          "then": {
            "required": ["options", "ok_values"],
            "properties": {"ok_values": {"items": {"$ref": "#/$defs/valueString"}}}
          }
        },
        {
          "if": {"properties": {"type": {"const": "text"}}},
          "then": {"properties": {"options": false, "ok_values": {"items": {"$ref": "#/$defs/valueString"}}}}
        }
      ]
    }
  }
}
```

Field IDs must be unique, limits finite and `min <= max` when both are present. Enum `ok_values` must be a subset of `options`. Submit a JSON number, boolean or string matching each field type exactly. Reject unknown keys, missing required values and numbers with more fractional places than configured. Limits are inclusive. Out-of-range numbers and valid enum, boolean or text values outside `ok_values` are persistable `ng` results. Text without `ok_values` and numbers without limits collect evidence without imposing a verdict. Compare enum and text values case-sensitively after trimming outer whitespace. An omitted optional value contributes no verdict. Field-level photo policies apply to that field, independently of the sheet-level number of photos. Sheet `required` means at least one accepted photo. A field's `required` photo policy requires a photo when that field has a value. Sheet `none` prohibits all photos and conflicts with a field that explicitly allows photos. `self_role` and `mutual_role` are exact role names. `mutual_craft` is a tenant-visible station craft ID. Self signs using reauthentication. Mutual signs using reauthentication when requested by the action.

```json
{
  "schema_version": 1,
  "fields": [
    {"id": "torque", "label": "Torque / 扭矩", "type": "numeric", "unit": "N·m", "min": 2.8, "max": 3.2, "precision": 2, "required": true},
    {"id": "seal", "label": "Seal / 封签", "type": "boolean", "ok_values": [true], "required": true},
    {"id": "surface", "label": "Surface / 外观", "type": "enum", "options": ["clear", "marked"], "ok_values": ["clear"], "required": true, "photo_policy": "required"},
    {"id": "note", "label": "Observation / 记录", "type": "text", "required": false}
  ],
  "photo_policy": "optional",
  "sign_policy": "self_and_mutual",
  "self_role": "Operator",
  "mutual_role": "Operator",
  "mutual_craft": 17,
  "mutual_reauth": true
}
```

### `bind_final_sn`

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "title": "BindFinalSn",
  "type": "object",
  "additionalProperties": false,
  "required": ["schema_version", "input_mode", "require_psn_scan"],
  "properties": {
    "schema_version": {"const": 1},
    "input_mode": {"const": "scan"},
    "require_psn_scan": {"type": "boolean"},
    "sn_prefix": {"type": "string", "minLength": 1, "maxLength": 100},
    "sn_length": {"type": "integer", "minimum": 1, "maximum": 100}
  }
}
```

Example parameters are `{"schema_version":1,"input_mode":"scan","require_psn_scan":true,"sn_prefix":"FG-","sn_length":15}`. Compare prefix and length after canonical SN normalization. If both are given, the normalized prefix cannot be longer than the length. Require a scan of the physically present PSN when `require_psn_scan` is true and otherwise use the established physical-unit focus. At compile time, every applicable route variant that contains `bind_final_sn` must launch a PSN before it, bind at most once and bind before any final-SN-dependent test, FQC or pack operation. Those variants must avoid a second final-SN assignment during initial label confirmation. Routes that already start under a final SN keep their current behavior. Include successful binding in the action progress and enforce it on step completion.

### `execution_shift_staffing`

`StaffingImport` is the entire file. `StaffingRow` is one canonical `rows` item. UTF-8 JSON values carry plant-local codes and dates. A header-only template has an empty `rows` array. Import preview requires at least one row and accepts up to 1000.

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "title": "ExecutionShiftStaffing",
  "type": "object",
  "additionalProperties": false,
  "required": ["template", "version", "rows"],
  "properties": {
    "template": {"const": "execution_shift_staffing"},
    "version": {"const": 1},
    "rows": {"type": "array", "maxItems": 1000, "items": {"$ref": "#/$defs/row"}}
  },
  "$defs": {
    "row": {
      "type": "object",
      "additionalProperties": false,
      "required": ["business_date", "line_code", "shift_code", "crew_multiplier"],
      "properties": {
        "business_date": {"type": "string", "format": "date", "pattern": "^[0-9]{4}-[0-9]{2}-[0-9]{2}$"},
        "line_code": {"type": "string", "minLength": 1, "maxLength": 50},
        "shift_code": {"type": "string", "minLength": 1, "maxLength": 50},
        "headcount": {"type": "integer", "minimum": 0, "maximum": 9999},
        "crew_multiplier": {"type": "number", "minimum": 0.001, "maximum": 100, "multipleOf": 0.001},
        "notes": {"type": "string", "maxLength": 500}
      }
    }
  }
}
```

Normalize one accepted key per field before validating. English aliases are case-insensitive with outer whitespace ignored. Trim outer whitespace for Chinese aliases. Reject unknown keys and multiple names for the same field as row errors, even if their values agree. Validate calendar dates and perform decimal comparisons without binary rounding. Resolve line and shift codes against the plant calendar. `headcount` records the staffing count when known and stays independent of the explicit multiplier. The preview response and all API writes outside the import use the canonical keys. Export in English uses canonical keys. To export a usable Chinese template with the alias keys, populate one example row using a visible valid line and shift occurrence, or return an empty `行` array when none is available.

| Canonical key | English alias | Chinese alias |
| --- | --- | --- |
| `template` | `Template` | `模板` |
| `version` | `Version` | `版本` |
| `rows` | `Rows` | `行` |
| `business_date` | `Business Date` | `生产日期` |
| `line_code` | `Line Code` | `产线编码` |
| `shift_code` | `Shift Code` | `班次编码` |
| `headcount` | `Headcount` | `班组人数` |
| `crew_multiplier` | `Crew Multiplier` | `班组系数` |
| `notes` | `Notes` | `备注` |

```json
{
  "template": "execution_shift_staffing",
  "version": 1,
  "rows": [
    {"business_date": "2026-12-06", "line_code": "A01", "shift_code": "DAY", "headcount": 8, "crew_multiplier": 1.25, "notes": "班组支援"}
  ]
}
```

```json
{
  "模板": "execution_shift_staffing",
  "版本": 1,
  "行": [
    {"生产日期": "2026-12-06", "产线编码": "A01", "班次编码": "DAY", "班组人数": 8, "班组系数": 1.25, "备注": "班组支援"}
  ]
}
```

## Wave 2 接口契约（Batch 2.1 与 2.2）

以下路径默认以 `/api/mes/v1` 为前缀，固定工位使用单独列出的绝对路径。完整方法、参数占位符与控制器见[路由清单](mes-v2-routes.txt)。资源维护使用 GET 列表、POST 创建、PUT 或 PATCH 更新、DELETE 删除，状态动作使用 POST。

### 1. 质量统计分析与报废原因

`GET /quality/analytics/overview` 接受 `from`、`to` 和可选 `line_id`，默认近 30 天，含首尾最多 366 天。响应包含一次通过率及日趋势 `fpy`、不合格分析 `ncr`、报废分布 `scrap` 和 `can_manage_reasons`。`/quality/scrap-reasons` 支持分页查询、维护和 `/{scrapReason}/toggle-active`。共享字典对租户只读，仅无租户的管理员或系统设置管理者可写。

### 2. 工装、计量仪器与定期维保

`GET /maintenance/options` 返回选项与管理权限，`GET /maintenance/calibration-alerts` 返回超期和 7 天内到期的仪器明细与数量。`/maintenance/tools`、`/maintenance/schedules`、`/maintenance/events` 分别维护台账、计划和维保工单。计划支持 `/{schedule}/toggle-active` 和 `POST /maintenance/schedules/generate`，后者跳过已有未结工单或本期已生成的计划，返回 `generated_count`。工单支持 `/{event}/start`、`complete`、`cancel`，完工可登记 `actual_cost`、`resolution_notes`、`next_service_at`。

### 3. 工单停复产、在制变更与班组交接班

- `GET /work-orders/{workOrder}/control` 返回停产记录、变更单、选项和编辑、审批权限。同一工单下，`POST /stop` 接收 `type`、`reason` 和可选 `requires_change`，`POST /resume` 可关联已生效的 `change_request_id`，`POST /change-requests` 创建变更草稿。
- `GET /work-orders/change-requests` 按状态分页。对 `/work-orders/change-requests/{changeRequest}` 使用 GET 查看、PUT 或 PATCH 更新草稿，追加 `submit`、`approve`、`reject`、`cancel` 或 `apply` 执行动作。申请人不能审批自己的变更，驳回须填写原因。
- `GET /shift-handovers` 查询历史，`GET /shift-handovers/preview` 预览当前班次产量、报废、在制及差异，可按 `line_id` 限定范围。`POST /shift-handovers` 可携带 `window_start` 与 `notes`。服务端重算快照，拒绝过期班次和同范围同班次的重复确认。

### 4. Reverb 私有实时频道

`GET /me` 的 `realtime_enabled`（`me.realtime_enabled`）在广播驱动为 `reverb` 或 `pusher` 时为真。私有频道 `mes.tenant.{tenant}.{topic}` 使用租户 ID，无租户时使用 `g`。主题为 `wallboard`、`orders`、`quality`、`maintenance`、`terminal`，服务端逐主题鉴权。提交后发送 `mes.updated`，Echo 监听 `.mes.updated`。消息仅含 `topic`、固定原因码 `reason`、可空 `entity_id` 与时间 `at`。客户端按原接口权限重新读取数据，保留原有轮询或手动刷新。

### 5. 开放集成中心

- `/settings/webhooks` 维护回调。对 `/{webhook}` 可执行 `toggle`、`test`，通过 `GET /settings/webhooks/{webhook}/deliveries` 分页查看投递记录。测试请求返回 201 表示已创建投递记录。异步投递的 `data.delivery.status` 初始为 `pending`，同步投递返回 `success` 或 `failed`。失败时 `data.delivery.last_error` 和 `message` 说明原因。自动生成的签名密钥仅在创建响应的 `signing_secret_once` 中返回。仅无租户管理员可通过 `PUT /settings/webhooks/allowlist` 更新内网白名单 `entries`。
- `/settings/api-keys` 管理密钥的权限范围 `scopes`、来源限制 `ip_allowlist` 与有效期 `expires_at`。仅创建响应包含 `plaintext_key`，后续查询提供前缀。`POST /settings/api-keys/{apiKey}/toggle` 启停密钥，DELETE 吊销密钥并停用关联回调。

## Wave 3 接口契约

个人工作台使用 `/api/mes/v1` 前缀，固定工位使用下文列出的绝对路径。以下接口按租户和业务权限校验资源归属，售后账号不可访问。完整方法、路径参数和控制器见[路由清单](mes-v2-routes.txt)。

### 1. 可视化甘特排程与产能负荷

`/api/mes/v1/planning` 下的排程接口允许有工单查看权限的用户读取。管理员、主管以及具备 `execution.supervise`、`create work orders` 或 `edit work orders` 权限的用户可编辑。工单和产线均受当前用户的可见范围限制。

| 方法与相对路径 | 请求与响应 |
| --- | --- |
| `GET /schedule` | 可传 `start_date`、`line_id` 和 `view_mode`（`daily`、`weekly`、`monthly`，默认周视图）。返回 `can_edit`、日期范围、产线、班次、已排工单 `work_orders`、待排工单 `backlog_orders`、缺料标记及维保时段。 |
| `PUT 或 PATCH /schedule/orders/{workOrder}` | 调整 `line_id`、`priority`（1 至 5）、计划起止时间、交期、周次、班次或附加排程。传入 `extra_placements` 时按完整列表替换，最多 20 项。 |
| `PATCH /schedule/orders/{workOrder}/resize` | 调整 `planned_start_at`、`planned_end_at`、`end_date` 或 `end_shift_number`。计划结束时间必须晚于开始时间。 |
| `GET /schedule/changes` | `limit` 为 1 至 100，默认 50。按最新变更优先返回 `before`、`after`、操作人及撤销时间。 |
| `POST /schedule/changes/{change}/undo` | 恢复变更前的排程。已撤销或当前排程与变更后快照不符时返回 422。 |
| `GET /capacity` | 按 `axis`（`line`、`workstation`）及 `granularity`（`day`、`week`）查询。可传 `line_id`、`start_date`、`days`（1 至 90，默认 14）或 `weeks`（1 至 26，默认 8）。返回 `grid.buckets` 和 `grid.resources`，单元格含日历、可用和计划工时，未估算数量及负荷率 `load_pct`。无可用工时时负荷率为 `null`。 |
| `GET /capacity/cell-orders` | 必传 `line_id`、`start`、`end`，日期含首尾，最多 7 天。返回该产线时段内的 `orders`、各工单工时及未估算标记。 |

调整与撤销成功后返回 `work_order_id`、`change_log_id` 和 `conflict`。同产线时段重叠时返回 409 和 `SCHEDULE_CONFLICT`，用户确认后可带布尔值 `force_conflict=true` 重试。已锁版下达的工单仍禁止跨线调度，含附加排程，违反时返回 422。

### 2. 工程文档管理与交互式 3D / HTML 签名查看器

- `GET /api/mes/v1/engineering/documents` 必传 `entity_type` 和 `entity_id`。支持 `product_type`、`product_revision`、`process_template`、`template_step`、`material` 和 `subassembly`。管理员、主管、工艺工程师或持有 `manage engineering documents` 权限的用户可维护文档，另有 `execution.quality`、`view engineering documents` 或 `view work orders` 权限之一即可读取。
- 同路径 POST 使用 `multipart/form-data`，除归属字段外必传 `file`、`revision`，可传 `document_type`、`effective_from`、`effective_to` 和 `entry_point`。成功返回 201。对 `/{document}/release` 和 `/{document}/obsolete` 发起 POST，状态依次为草稿、已发布、已作废。`DELETE /{document}` 仅允许删除从未发布的文档，非法状态转换返回 422。
- 个人流转卡通过 `GET /api/mes/v1/orders/{workOrder}/engineering-documents` 读取下达时冻结的文档快照，包含 `document_id`、`revision`、`package_type`、`checksum` 等。固定工位通过 `GET /station-terminal/inline/engineering-documents/orders/{workOrder}` 读取同一快照，工单必须属于绑定产线。工位请求须携带当前工牌的 `X-Station-Session`，会话不匹配返回 409。只读请求不锁定工位绑定行，响应禁止缓存。
- 上述三种列表路径均可追加 `/{document}/download` 或 `/{document}/viewer-url` 并以 GET 读取。工单入口仅允许访问快照内的文档，越界返回 404。下载接口仅对文件内容匹配的 PDF 和图片允许内联显示，其他文件作为附件下载。交互式 HTML 单文件或 ZIP 包可取得短时签名的 `url` 和 `entry_point`，缺少有效交互入口返回 422。查看器以 `sandbox="allow-scripts"` 隔离内容，静态资源分别签名。签名地址和文件响应使用 `Cache-Control: private, no-store`。

### 3. 测试台多轮日志导入与工业设备联网中心

#### 测试台 JSONL 导入

`POST /api/mes/v1/orders/{workOrder}/testing/import-jsonl` 需要 `execution.device` 权限，每分钟最多 30 次。必传同产线的启用工位 `station_id`，可传 `unit_id`、`step` 限定单台和工序。客户端选择上传 `file`（最大 10 MB）或提交 `jsonl` 文本（最多 2,097,152 个字符）。每个非空行须为 JSON 对象，支持单行原生记录、以 `t=cycle` 开始的紧凑记录和以 `evt=run_start` 开始的事件流，单次最多 200 轮。

格式错误、超限或没有可解析轮次时返回 422。可解析轮次按测试时间排序，逐轮独立提交。已配置报告的工序进入报告匹配流程，其他工序通过测试日志导入流程处理。响应含 `total`、`imported`、`duplicates`、`failed` 和 `results`。每轮以 `line` 标明起始行，`status` 为 `imported`、`duplicate` 或 `failed`，可附带运行号、序列号、判定、报告状态或失败说明。

#### 设备联网

以下路径相对 `/api/mes/v1/connectivity`。管理员及具备 `manage system settings` 或 `tab:connectivity` 权限的用户可管理连接。主管以及仅持有 `execution.supervise` 或 `tab:machine_counters` 权限的用户可访问选项、计数器和监控接口。

- `GET /options` 返回 `can_manage`、`is_admin`、产线、工位、计数来源和工序。对 `/connections` 使用 GET 查询、POST 创建，按 `/{connection}` 使用 GET 查看详情、PUT 或 PATCH 更新、DELETE 删除。创建时提交 `name`、`protocol` 和同名配置对象，协议为 `mqtt`、`modbus` 或 `opcua`，创建后不可切换。MQTT 与 Modbus 端口均为 1 至 32767。响应以 `has_password`、`has_client_key`、`has_ca_cert` 和 `has_client_cert` 标记凭据是否已配置。证书留空时保留原值，清除时提交 `mqtt.clear_ca_cert` 或 `opcua.clear_client_cert`，同时提交新值会返回 422。调整产线时若点位或计数器仍关联其他产线的工位，也会返回 422。
- 在 `/connections/{connection}` 下，`POST /toggle` 启停连接，`GET /messages` 分页返回报文编号、主题、处理状态和接收时间。MQTT 使用 `/topics` 维护主题和 `/topics/{topic}/mappings` 维护动作映射，Modbus 与 OPC UA 使用 `/tags` 维护点位。主题和点位支持 GET 列表，映射随主题返回。三类资源均支持 POST 创建，按编号使用 PUT 或 PATCH 更新、DELETE 删除。
- `GET /counters` 查询计数器，返回的 `line_id` 与 `tag_workstation_id` 用于筛选可配置的工位。`POST /counters/register` 按 `source_type`（`tag` 或 `mapping`）与 `source_id` 注册，新建返回 201，已有通道返回 200。`PUT 或 PATCH /counters/{counter}` 提交 `mode`、`kind`、`workstation_id`、`note` 及可选的 `batch_step_id`。
- 在 `/counters/{counter}` 下，`POST /reset` 需填写 `note` 重设基线，`GET /readings` 分页查询读数，`kind` 记录采集时的计数类型，仅 `good` 读数可补记合格数。`POST /readings/{reading}/review` 提交 `decision` 与 `note`，选择 `apply` 时须指定 `batch_step_id`，选择 `dismiss` 时忽略读数。仅模拟计数器可用 `POST /simulate` 提交 `value` 及可选的 `timestamp`、`event_id`。
- `GET /monitor` 返回工位状态与运行指标。`POST /monitor/workstations/{workstation}/state` 提交 `state` 和可选 `note`。管理员界面通过 `GET /gateway-tokens` 列出本人网关令牌，POST 同路径提交 `name` 签发，明文仅在创建响应的 `plain_text_token` 中显示一次。`DELETE /gateway-tokens/{token}` 吊销本人网关令牌。

### 4. 欠料远程审批、严重度通知、FQC 欠料可视与 `[project]` 发号补充契约

- `GET /api/mes/v1/home` 保留原有总览计数，并按租户与用户可见产线范围追加 `pending_shortage_requests_count`、`pending_shortage_requests`、`severe_quality_holds_count`、`critical_quality_holds_count`、`major_quality_holds_count` 与 `severe_quality_holds`。
- `GET /api/mes/v1/quality/fqc-queue` 接受 `status?:"ready"|"shortage_blocked"|"all"`（默认 `"ready"`），返回 `meta.counts: {ready, shortage_blocked, all}` 与每行 `fqc_blocked_by_shortage`、`open_shortages_count`、`open_shortages_summary`、`historical_shortages_count`；详情模式（`?unit_id=`）返回 `shortages`、`open_shortages_count` 与 `fqc_blocked_by_shortage`，存在未关闭欠料时仍硬拦截 FQC 签署与打回。
- `GET /api/mes/v1/quality/holds` 返回 `defect_code.severity` 并支持按严重度筛选；`POST /api/mes/v1/quality/rework` 支持对普通非测试工序上的活跃 `ipqc` 冻结发起返工，`completionBlockers` 在关联返工与冻结未关闭前禁止提前完工过站。
- `LotPatternFormatter` 新增 `[project]` 动态变量解析 `WorkOrder.erp_project_no`（`material_serial` 禁用），并在递增流水号前校验项目号有效性及结果长度上限。

### 5. 产线一键/批量签收、出库/备料/出厂测试报告 PDF、工艺协同权限、每日首件 IPQC、ERP 缺 SN 提醒与工单自动发号

1. **产线领料一键 / 批量签收（任务 1）**：
   - `POST /api/mes/v1/warehouse/vouchers/{voucher}/batch-receive`（需 `execution.material_sign` 及租户/产线范围）：支持空载荷或 `mode:"all"` 整单签收，或指定 `transfer_ids` / `line_ids` / `items:[{transfer_id}]`（最多 500 条）批量足量签收；返回 `Voucher` 详情及 `batch_result: {signed_count, signed_transfer_ids, skipped}`；发料单详情下 `execution_transfers[]` 新增 `can_sign`、`blocked_reason`。原单行 `POST .../lines/{line}/receive` 核量与短缺差异签收完整保留。
   - `POST /station-terminal/material-sign/batch-sign`（`X-Station-Session` + 可选 `X-Material-Sign-Token`，必传 UUID `operation`）：支持按 `voucher_id` 整单一键签收或按同产线 `transfer_ids[]` 批量签收，按 `(worker_session, operation_id)` 记录幂等回执（同载荷返回 `replayed:true` + 最新队列，异载荷返回 409，PG17 使用事务级建议锁串行化）。扫描发料单号仍定位筛选该单。
2. **工艺步骤协同权限细分与编辑人自签核（任务 2）**：
   - 新增细粒度权限 `execution.route.edit_quality`（过程检验表与拍照必拍开关、抽检/每日首件频次、NG 返工流向）、`execution.route.edit_ehs`（PPE 与安全注意事项）、`execution.route.edit_tools`（工装工具清单）。持有任一权限可读取工艺路线与草稿并通过 `PUT /api/mes/v1/engineering/routes/{revision}/draft`（及 `.../revisions/{revision}/route/draft`）保存对应白名单字段；修改白名单外字段、增删改排工序或破坏含工程门禁的检验表动作返回 403，成功变更写入 `audit_logs`。
   - `POST .../approve` 移除 `edited_by !== actor->id` 独立签核硬限制，允许具备 `execution.quality` 的草稿编辑人直接质量签核通过（仍强制校验 `execution.quality`、草稿 token 与质量指纹）。
3. **按天首件检验 / 每日首台必检（任务 3）**：
   - 工艺工序新增可选布尔字段 `steps[].ipqc_daily_first`（默认 `false`；关闭时不写入冻结快照键以保持旧路由质量指纹不变），支持独立开启或与 `ipqc_every`（每 N 台）组合；贴码前工序禁用。
   - 按 `config('app.timezone')` 自然日与 `(work_order_id, step_no)` 统一判定过站拦截、工位终端动作、工单待办、IPQC 平板待检队列（`GET /api/mes/v1/quality/ipqc-queue` 与 `.../ipqc-units/{unit}` 补充可空 `ipqc_reason`：`"每日首件必检"` / `"本台必检巡检"`）及跨午夜安全 FQC 终检（按每道工序有效过站 `finished_at` 回查当日首检）。
4. **ERP 只读发料同步接通与同步后缺 SN 码汇总（任务 4）**：
   - `ErpReadSyncService::overview()` 增补 `configured_feeds` 与 `available_scopes`；配置支持 `MES_ERP_DISPATCH_READ_URL`、`MES_ERP_DISPATCH_READ_FILE` 及可选白名单 `MES_ERP_READ_ALLOWED_HTTP_HOSTS`（默认空，仅放行 HTTPS 或回环 HTTP），配套新增 `php artisan execution:push-erp-dispatches` 只读推送命令。
   - `POST /api/v1/erp/material-dispatches/import` 每行结果增补 `material_lot_id` 与 `work_order_no`，响应 `data` 增补 `missing_serial_lots`；`POST /api/mes/v1/warehouse/erp/sync`、`GET /warehouse/erp/sync-runs/{run}`、`POST /settings/erp-sync/trigger` 与 `GET /settings/erp-sync/jobs/{run}` 实时计算并返回 `missing_serial_lots`（排除非序列号、已降级、停用或过期批次）与 `missing_serial_summary: {lot_count, total_missing}`，前端同步完成后自动弹出缺 SN 提醒并一键打开 `LotSerialSupplementModal`。
5. **仓库出库单与备料单服务端 PDF（任务 5）**：
   - 新增 `GET /api/mes/v1/warehouse/vouchers/{voucher}/outbound-pdf`（可选 `transfer_ids` 过滤本次出库与 `disposition=inline|attachment`，默认 `inline`），`POST .../lines/{line}/issue` 与 `POST .../batch-issue` 增补 `last_issued_transfer_ids` 和 `outbound_pdf_url` 供前端自动弹出打印引导；`GET .../prep-list/export` 扩展支持 `format=pdf`（支持 `summary` / `by_job` / `by_workstation` 三种模式）。
6. **一页纸《出厂测试报告》PDF 导出（任务 6）**：
   - 新增内部追溯 `GET /api/mes/v1/trace/factory-test-report?q=<SN>&disposition=inline|attachment`（同 `/trace/search` 权限与租户/产线隔离，支持 `q` 或 `serial` 及 PSN/别名）与售后追溯 `GET /api/mes/v1/after-sales/factory-test-report?serial=<SN>&disposition=inline|attachment`（同 `/after-sales/unit` 权限且仅限已发运成品），返回 A4 PDF 及 `X-Content-SHA256`、`X-Content-Type-Options: nosniff`；`/trace/search`（`type=serial`）与 `/after-sales/unit` 同步附带 `factory_test_report_url`。
7. **MES 工单号按编码规则自动生成（任务 7）**：
   - `LotSequence` 新增 `purpose = "work_order"`（长度上限 100 字符，禁止绑定 `material_id`，`GET /api/mes/v1/lot-sequences/options` 返回 5 类用途）。
   - 新增 `GET /api/mes/v1/planning/order-no-preview?revision_id=&erp_project_no=` 只读预览接口（不递增计数器，返回 `configured`、`preview`、`rule_id`、`rule_name`、`scope`、`requires_project`、`project_error`）。
   - `POST /api/mes/v1/planning/orders` 支持省略 `order_no`/`plan_ref` 或显式传 `auto_generate_order_no: true` 与幂等键 `request_key`（`execution_order_groups.request_key` 部分唯一索引）原子自动发号，事务内自动跳过已占用编号并保留跨线 `-01` / `-02` 拆分；手工覆盖 `order_no` 且 `auto_generate_order_no: false` 不消耗发号计数器，显式关闭自动编号且留空工单号返回 422。
