# OpenMES 简体中文版

本分支以 OpenMES 社区版 `v0.30.0` 为基线。界面词条、表单提示、安装向导和打印模板均有手工中文翻译。

在系统设置中选择「简体中文」，或部署时设置 `APP_LOCALE=zh-CN`。通过「设置 → 数据」载入官方示例后，产品、产线、工位、工艺、物料、工单说明等演示内容使用中文。条码、序列号、工单号和系统标识继续按业务规则使用。

本分支提供采购扫码收货、单台工艺执行、质量放行和按销售单发运。岗位步骤、ERP 快照格式及设备接口见[逐台生产操作手册](docs/training/serial-production-zh.md)。

数据库自带的 PDF 字体可能不含中文字形。可用一份允许嵌入的简体中文 TrueType 字体注册报表及标签字体。

```sh
cd backend
php artisan openmes:register-chinese-pdf-font /path/to/chinese-font.ttf
```

[上游项目](https://github.com/Mes-Open/OpenMes) · [许可证](LICENSE)
