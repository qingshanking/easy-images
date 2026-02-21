<?php
// 设置错误报告
error_reporting(E_ALL);
ini_set("display_errors", 1);

// 引入配置
$config = require_once 'config.php';
$siteConfig = $config["site"];
$uploadConfig = $config["upload"];
$oidcConfig = $config["oidc"];

// 检查认证
session_start();

// OIDC功能函数
function getOidcDiscoveryConfig($issuer, $timeout = 10)
{
    $discoveryUrl = rtrim($issuer, "/") . "/.well-known/openid-configuration";

    $context = stream_context_create([
        "http" => [
            "timeout" => $timeout,
            "method" => "GET",
            "header" => "Accept: application/json",
        ],
    ]);

    $response = @file_get_contents($discoveryUrl, false, $context);
    if ($response === false) {
        throw new Exception("无法连接到OIDC发现端点");
    }

    $config = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception("OIDC发现端点响应格式错误");
    }

    return $config;
}

function generateOidcAuthUrl($oidcConfig, $discoveryConfig)
{
    $params = [
        "client_id" => $oidcConfig["client_id"],
        "redirect_uri" => $oidcConfig["redirect_uri"],
        "response_type" => $oidcConfig["response_type"],
        "scope" => $oidcConfig["scope"],
        "state" => $oidcConfig["state"],
    ];

    $authUrl =
        $discoveryConfig["authorization_endpoint"] .
        "?" .
        http_build_query($params);
    return $authUrl;
}

function exchangeCodeForToken($code, $oidcConfig, $discoveryConfig)
{
    $tokenData = [
        "grant_type" => "authorization_code",
        "code" => $code,
        "redirect_uri" => $oidcConfig["redirect_uri"],
        // 注意：不再在body中传递client_id
    ];

    // 创建Basic认证头
    $authString = base64_encode(
        $oidcConfig["client_id"] . ":" . $oidcConfig["client_secret"]
    );

    $timeout = $oidcConfig["timeout"] ?? 10;

    $context = stream_context_create([
        "http" => [
            "timeout" => $timeout,
            "method" => "POST",
            "header" => [
                "Content-Type: application/x-www-form-urlencoded",
                "Authorization: Basic " . $authString,
            ],
            "content" => http_build_query($tokenData),
        ],
    ]);

    $response = @file_get_contents(
        $discoveryConfig["token_endpoint"],
        false,
        $context
    );
    if ($response === false) {
        // 获取HTTP错误信息
        $error = error_get_last();
        $httpError = isset($http_response_header)
            ? implode("\n", $http_response_header)
            : "无HTTP响应头";
        throw new Exception(
            "无法获取访问令牌。错误信息：" .
                ($error["message"] ?? "未知错误") .
                "\nHTTP响应头：\n" .
                $httpError
        );
    }

    // 调试：记录原始响应
    error_log("Token endpoint response: " . $response);

    $token = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception(
            "令牌响应格式错误。原始响应：" .
                $response .
                "\nJSON错误：" .
                json_last_error_msg()
        );
    }

    // 调试：检查OIDC错误响应
    if (isset($token["error"])) {
        throw new Exception(
            "OIDC错误：" .
                $token["error"] .
                (isset($token["error_description"])
                    ? " - " . $token["error_description"]
                    : "")
        );
    }

    return $token;
}

function getUserInfo($accessToken, $discoveryConfig, $timeout = 10)
{
    $context = stream_context_create([
        "http" => [
            "timeout" => $timeout,
            "method" => "GET",
            "header" => "Authorization: Bearer " . $accessToken,
        ],
    ]);

    $response = @file_get_contents(
        $discoveryConfig["userinfo_endpoint"],
        false,
        $context
    );
    if ($response === false) {
        throw new Exception("无法获取用户信息");
    }

    $userInfo = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception("用户信息响应格式错误");
    }

    return $userInfo;
}

function validateUserExists($userInfo)
{
    // 这里可以根据您的需求验证用户是否存在
    // 例如：检查特定的用户属性、查询数据库等

    // 示例：检查用户是否有email属性（基本验证）
    if (empty($userInfo["email"]) && empty($userInfo["sub"])) {
        return false;
    }

    // 示例：检查用户是否在允许的域名中
    // if (isset($userInfo['email']) && !str_ends_with($userInfo['email'], '@yourcompany.com')) {
    //     return false;
    // }

    return true;
}

// 处理OIDC回调
if (isset($_GET["code"]) && isset($_GET["state"])) {
    try {
        // 验证state参数（防止CSRF攻击）
        //if ($_GET['state'] !== $oidcConfig['state']) {
        //    throw new Exception('无效的状态参数');
        //}

        // 获取OIDC发现配置
        $discoveryConfig = getOidcDiscoveryConfig($oidcConfig["issuer"], $oidcConfig["timeout"]);

        // 交换授权码获取令牌
        $token = exchangeCodeForToken(
            $_GET["code"],
            $oidcConfig,
            $discoveryConfig
        );

        if (!isset($token["access_token"])) {
            throw new Exception("未获取到访问令牌");
        }

        // 获取用户信息
        $userInfo = getUserInfo($token["access_token"], $discoveryConfig, $oidcConfig["timeout"]);

        // 验证用户是否存在
        if (!validateUserExists($userInfo)) {
            throw new Exception("用户验证失败，您没有访问权限");
        }

        // 登录成功，保存用户信息到session
        $_SESSION["authenticated"] = true;
        $_SESSION["user_info"] = $userInfo;
        $_SESSION["login_method"] = "oidc";

        header("Location: " . $_SERVER["PHP_SELF"]);
        exit();
    } catch (Exception $e) {
        $loginError = "OIDC登录失败：" . $e->getMessage();
    }
}

// 处理登出
if (isset($_GET["logout"])) {
    session_destroy();
    header("Location: " . $_SERVER["PHP_SELF"]);
    exit();
}

// 检查是否已认证
if (!isset($_SESSION["authenticated"]) || $_SESSION["authenticated"] !== true) {

    // 生成OIDC登录URL
    $oidcAuthUrl = "";
    try {
        $discoveryConfig = getOidcDiscoveryConfig($oidcConfig["issuer"], $oidcConfig["timeout"]);
        $oidcAuthUrl = generateOidcAuthUrl($oidcConfig, $discoveryConfig);
    } catch (Exception $e) {
        $oidcError = "OIDC配置错误：" . $e->getMessage();
    }

    // 显示登录表单
    ?>
    <!DOCTYPE html>
    <html lang="zh-CN">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?php echo htmlspecialchars($siteConfig["login_title"]); ?></title>
        <style>
            body {
                font-family: 'Microsoft YaHei', Arial, sans-serif;
                background-color: #f5f5f5;
                display: flex;
                justify-content: center;
                align-items: center;
                min-height: 100vh;
                margin: 0;
            }
            .login-container {
                background: white;
                padding: 40px;
                border-radius: 10px;
                box-shadow: 0 2px 10px rgba(0,0,0,0.1);
                width: 100%;
                max-width: 400px;
            }
            h1 {
                text-align: center;
                color: #333;
                margin-bottom: 30px;
            }

            .oidc-button {
                background-color: #28a745;
                width: 100%;
                padding: 12px;
                color: white;
                border: none;
                border-radius: 5px;
                font-size: 16px;
                cursor: pointer;
                transition: background-color 0.3s;
                margin-bottom: 10px;
                text-decoration: none;
                display: block;
                text-align: center;
            }
            .oidc-button:hover {
                background-color: #218838;
            }
            .error {
                background-color: #f8d7da;
                color: #721c24;
                border: 1px solid #f5c6cb;
                padding: 10px;
                border-radius: 5px;
                margin-bottom: 20px;
                display: <?php echo isset($loginError) ? "block" : "none"; ?>;
            }


        </style>
    </head>
    <body>
        <div class="login-container">
            <h1>系统登录</h1>
            
            <?php if (isset($loginError)): ?>
            <div class="error">
                <?php echo htmlspecialchars($loginError); ?>
            </div>
            <?php endif; ?>
            
            <?php if (isset($oidcError)): ?>
            <div class="error">
                <?php echo htmlspecialchars($oidcError); ?>
            </div>
            <?php endif; ?>
            
            <?php if ($oidcAuthUrl): ?>
            <a href="<?php echo htmlspecialchars(
                $oidcAuthUrl
            ); ?>" class="oidc-button" style="display: block; text-align: center; text-decoration: none; color: white; padding: 12px; background-color: #28a745; border-radius: 5px; margin-bottom: 20px;">
                🔐 OIDC 登录
            </a>
            <?php else: ?>
            <div class="error">
                OIDC配置错误，请联系管理员
            </div>
            <?php endif; ?>
        </div>
    </body>
    </html>
    <?php exit();
}

function generateFilePath($originalName)
{
    // 获取文件扩展名
    $extension = pathinfo($originalName, PATHINFO_EXTENSION);

    // 获取当前时间
    $now = new DateTime();
    $year = $now->format("Y");
    $month = $now->format("m");

    // 获取毫秒时间戳
    $microtime = microtime(true);
    $timestamp = str_replace(".", "", sprintf("%.3f", $microtime));

    // 构建新的文件路径
    $newPath = "usr/upload/{$year}/{$month}/{$timestamp}.{$extension}";

    return $newPath;
}

function createDirectory($filePath)
{
    $directory = dirname($filePath);
    if (!is_dir($directory)) {
        if (!mkdir($directory, 0755, true)) {
            return false;
        }
    }
    return true;
}

function validateFile($file, $uploadConfig)
{
    // 检查文件是否上传成功
    if ($file["error"] !== UPLOAD_ERR_OK) {
        return "文件上传失败，错误代码：" . $file["error"];
    }

    // 检查文件大小
    if ($file["size"] > $uploadConfig["max_file_size"]) {
        return "文件大小超过限制（最大" . $uploadConfig["max_file_size_mb"] . "MB）";
    }

    // 检查文件类型
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $file["tmp_name"]);
    finfo_close($finfo);

    if (!in_array($mimeType, $uploadConfig["allowed_types"])) {
        return "不支持的文件类型：" . $mimeType;
    }

    // 检查文件扩展名
    $extension = strtolower(pathinfo($file["name"], PATHINFO_EXTENSION));

    if (!in_array($extension, $uploadConfig["allowed_extensions"])) {
        return "不支持的文件扩展名：" . $extension;
    }

    return null;
}

// 处理文件上传
$uploadMessage = "";
$uploadSuccess = false;
$uploadedFilePath = "";

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_FILES["file"])) {
    try {
        $file = $_FILES["file"];

        // 验证文件
        $validationError = validateFile($file, $uploadConfig);
        if ($validationError) {
            throw new Exception($validationError);
        }

        // 生成新的文件路径
        $newFilePath = generateFilePath($file["name"]);

        // 创建目录
        if (!createDirectory($newFilePath)) {
            throw new Exception("无法创建上传目录");
        }

        // 移动文件到新位置
        if (!move_uploaded_file($file["tmp_name"], $newFilePath)) {
            throw new Exception("文件保存失败");
        }

        $uploadMessage = "文件上传成功！";
        $uploadSuccess = true;
        $uploadedFilePath = $newFilePath;
    } catch (Exception $e) {
        $uploadMessage = "上传失败：" . $e->getMessage();
        $uploadSuccess = false;
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($siteConfig["title"]); ?></title>
    <style>
        body {
            font-family: 'Microsoft YaHei', Arial, sans-serif;
            max-width: 800px;
            margin: 50px auto;
            padding: 20px;
            background-color: #f5f5f5;
        }
        .container {
            background: white;
            padding: 30px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        h1 {
            text-align: center;
            color: #333;
            margin-bottom: 30px;
        }
        .form-group {
            margin-bottom: 20px;
        }
        label {
            display: block;
            margin-bottom: 8px;
            font-weight: bold;
            color: #555;
        }
        input[type="file"] {
            width: 100%;
            padding: 10px;
            border: 2px dashed #ddd;
            border-radius: 5px;
            background-color: #fafafa;
            cursor: pointer;
        }
        input[type="file"]:hover {
            border-color: #007bff;
            background-color: #f0f8ff;
        }
        button {
            width: 100%;
            padding: 12px;
            background-color: #007bff;
            color: white;
            border: none;
            border-radius: 5px;
            font-size: 16px;
            cursor: pointer;
            transition: background-color 0.3s;
        }
        button:hover {
            background-color: #0056b3;
        }
        .message {
            margin-top: 20px;
            padding: 15px;
            border-radius: 5px;
            display: <?php echo $uploadMessage ? "block" : "none"; ?>;
        }
        .success {
            background-color: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        .error {
            background-color: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        .file-info {
            margin-top: 15px;
            padding: 10px;
            background-color: #e9ecef;
            border-radius: 5px;
            font-size: 14px;
        }
        .uploaded-files {
            margin-top: 30px;
            padding: 20px;
            background-color: #f8f9fa;
            border-radius: 5px;
        }
        .file-list {
            list-style: none;
            padding: 0;
        }
        .file-list li {
            padding: 8px 0;
            border-bottom: 1px solid #dee2e6;
        }
        .file-list li:last-child {
            border-bottom: none;
        }
        
                .file-item {
            display: flex;
            align-items: center;
            padding: 15px 0;
            border-bottom: 1px solid #dee2e6;
        }
        .file-preview {
            margin-right: 15px;
            flex-shrink: 0;
        }
        .file-thumbnail {
            width: 60px;
            height: 60px;
            object-fit: cover;
            border-radius: 5px;
            cursor: pointer;
            border: 2px solid #ddd;
            transition: border-color 0.3s;
        }
        .file-thumbnail:hover {
            border-color: #007bff;
        }
        .file-icon {
            width: 60px;
            height: 60px;
            background-color: #f8f9fa;
            border: 2px solid #ddd;
            border-radius: 5px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 12px;
            font-weight: bold;
            color: #666;
        }
        .file-extension {
            text-align: center;
        }
        .file-info {
            flex: 1;
        }
        /* 图片预览模态框 */
        .image-modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0,0,0,0.8);
        }
        .image-modal-content {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            max-width: 90%;
            max-height: 90%;
        }
        .image-modal img {
            width: 100%;
            height: auto;
            border-radius: 5px;
        }
        .image-modal-close {
            position: absolute;
            top: 15px;
            right: 35px;
            color: #fff;
            font-size: 40px;
            font-weight: bold;
            cursor: pointer;
        }
        .image-modal-close:hover {
            color: #ccc;
        }
        
        .upload-area {
    width: 100%;
    min-height: 200px;
    border: 2px dashed #ddd;
    border-radius: 10px;
    background-color: #fafafa;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: all 0.3s ease;
    position: relative;
}

.upload-area:hover {
    border-color: #007bff;
    background-color: #f0f8ff;
}

.upload-area.dragover {
    border-color: #007bff;
    background-color: #e3f2fd;
    transform: scale(1.02);
}

.upload-content {
    text-align: center;
    padding: 20px;
}

.upload-icon {
    font-size: 48px;
    margin-bottom: 15px;
}

.paste-hint {
    font-size: 12px;
    color: #666;
    margin-top: 5px;
}

.select-file-btn {
    margin-top: 15px;
    padding: 8px 16px;
    background-color: #6c757d;
    color: white;
    border: none;
    border-radius: 5px;
    cursor: pointer;
}

.select-file-btn:hover {
    background-color: #5a6268;
}

    </style>
</head>
<body>
    <div class="container">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 30px;">
            <div>
                <h1 style="margin: 0;"><a href="<?php echo htmlspecialchars($siteConfig["site_url"]); ?>" style="text-decoration: none;"><?php echo htmlspecialchars($siteConfig["app_name"]); ?></a></h1>
                <?php if (
                    isset($_SESSION["login_method"]) &&
                    $_SESSION["login_method"] === "oidc" &&
                    isset($_SESSION["user_info"])
                ): ?>
                <div style="font-size: 14px; color: #666; margin-top: 5px;">
                    欢迎，<?php echo htmlspecialchars(
                        $_SESSION["user_info"]["name"] ??
                            ($_SESSION["user_info"]["email"] ?? "用户")
                    ); ?>
                    <?php if (isset($_SESSION["user_info"]["email"])): ?>
                        (<?php echo htmlspecialchars(
                            $_SESSION["user_info"]["email"]
                        ); ?>)
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <a href="?logout=1" style="background-color: #dc3545; color: white; padding: 8px 16px; text-decoration: none; border-radius: 5px; font-size: 14px;">登出</a>
        </div>
        
        <form method="POST" enctype="multipart/form-data" id="uploadForm">
            <div class="form-group">
                <label>选择文件：</label>
                <div class="upload-area" id="uploadArea">
                    <div class="upload-content">
                        <div class="upload-icon">📁</div>
                        <p>拖拽文件到此处或点击选择文件</p>
                        <p class="paste-hint">或按 Ctrl+V 粘贴图片</p>
                        <input type="file" id="file" name="file" style="display: none;">
                        <button type="button" class="select-file-btn">选择文件</button>
                    </div>
                </div>
            </div>
            <button type="submit" id="uploadBtn" style="display: none;">上传文件</button>
        </form>
        
        <?php if ($uploadMessage): ?>
        <div class="message <?php echo $uploadSuccess
            ? "success"
            : "error"; ?>">
            <?php echo htmlspecialchars($uploadMessage); ?>
            <?php if ($uploadSuccess && $uploadedFilePath): ?>
                <div class="file-info">
                    <strong>保存路径：</strong><?php echo htmlspecialchars($siteConfig["site_url"]); ?><?php echo htmlspecialchars(
                        $uploadedFilePath
                    ); ?><br>
                    <strong>原始文件名：</strong><?php echo htmlspecialchars(
                        $_FILES["file"]["name"]
                    ); ?><br>
                    <strong>文件大小：</strong><?php echo number_format(
                        $_FILES["file"]["size"] / 1024,
                        2
                    ); ?> KB
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        
       <div class="uploaded-files">
            <h3>已上传文件列表</h3>
            <?php
            // 显示已上传的文件
            $uploadDir = $uploadConfig["upload_dir"];
            if (is_dir($uploadDir)) {
                $files = [];
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($uploadDir)
                );
                foreach ($iterator as $file) {
                    if ($file->isFile()) {
                        $files[] = [
                            "path" => $file->getPathname(),
                            "name" => $file->getFilename(),
                            "size" => $file->getSize(),
                            "time" => $file->getMTime(),
                        ];
                    }
                }

                // 按时间倒序排列
                usort($files, function ($a, $b) {
                    return $b["time"] - $a["time"];
                });

                if (count($files) > 0) {
                    echo '<ul class="file-list">';
                    foreach (array_slice($files, 0, $uploadConfig["max_display_files"]) as $file) {
                        // 只显示指定数量的文件
                        $relativePath = str_replace("\\", "/", $file["path"]);
                        $relativePath = str_replace(
                            getcwd() . "/",
                            "",
                            $relativePath
                        );

                        // 获取文件扩展名
                        $extension = strtolower(
                            pathinfo($file["name"], PATHINFO_EXTENSION)
                        );

                        // 判断是否为图片文件
                        $isImage = in_array($extension, $uploadConfig["image_extensions"]);

                        echo '<li class="file-item">';

                        // 文件预览区域
                        echo '<div class="file-preview">';
                        if ($isImage) {
                            // 图片预览
                            echo '<img src="' .
                                htmlspecialchars($relativePath) .
                                '" alt="' .
                                htmlspecialchars($file["name"]) .
                                '" class="file-thumbnail" onclick="openImageModal(this.src, this.alt)">';
                        } else {
                            // 文件类型图标
                            echo '<div class="file-icon" data-type="' .
                                $extension .
                                '">';
                            echo '<span class="file-extension">' .
                                strtoupper($extension) .
                                "</span>";
                            echo "</div>";
                        }
                        echo "</div>";

                        // 文件信息区域
                        echo '<div class="file-info">';
                        echo "<strong>" .
                            htmlspecialchars($file["name"]) .
                            "</strong><br>";
                        echo "<small>路径: " . htmlspecialchars($siteConfig["site_url"]) . "" .
                            htmlspecialchars($relativePath) .
                            "</small><br>";
                        echo "<small>大小: " .
                            number_format($file["size"] / 1024, 2) .
                            " KB | ";
                        echo "上传时间: " .
                            date("Y-m-d H:i:s", $file["time"]) .
                            "</small>";
                        echo "</div>";

                        echo "</li>";
                    }
                    echo "</ul>";
                } else {
                    echo "<p>暂无上传文件</p>";
                }
            } else {
                echo "<p>上传目录不存在</p>";
            }
            ?>
        </div>
    </div>

    <!-- 图片预览模态框 -->
    <div id="imageModal" class="image-modal">
        <span class="image-modal-close" onclick="closeImageModal()">&times;</span>
        <div class="image-modal-content">
            <img id="modalImage" src="" alt="">
            <div id="modalCaption"></div>
        </div>
    </div>

    <script>
    function openImageModal(src, alt) {
        const modal = document.getElementById('imageModal');
        const modalImg = document.getElementById('modalImage');
        const modalCaption = document.getElementById('modalCaption');
        
        modal.style.display = 'block';
        modalImg.src = src;
        modalCaption.textContent = alt;
    }

    function closeImageModal() {
        document.getElementById('imageModal').style.display = 'none';
    }

    // 点击模态框外部关闭
    window.onclick = function(event) {
        const modal = document.getElementById('imageModal');
        if (event.target === modal) {
            modal.style.display = 'none';
        }
    }

    // ESC键关闭模态框
    document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape') {
            closeImageModal();
        }
    });
    document.addEventListener('DOMContentLoaded', function() {
    const uploadArea = document.getElementById('uploadArea');
    const fileInput = document.getElementById('file');
    const form = document.querySelector('form');

    // 点击上传区域选择文件
    uploadArea.addEventListener('click', function() {
        fileInput.click();
    });

    // 文件选择处理
    fileInput.addEventListener('change', function(e) {
        if (e.target.files.length > 0) {
            handleFileUpload(e.target.files[0]);
        }
    });

    // 拖拽功能
    uploadArea.addEventListener('dragover', function(e) {
        e.preventDefault();
        uploadArea.classList.add('dragover');
    });

    uploadArea.addEventListener('dragleave', function(e) {
        e.preventDefault();
        uploadArea.classList.remove('dragover');
    });

    uploadArea.addEventListener('drop', function(e) {
        e.preventDefault();
        uploadArea.classList.remove('dragover');
        
        const files = e.dataTransfer.files;
        if (files.length > 0) {
            handleFileUpload(files[0]);
        }
    });

    // 粘贴功能
    document.addEventListener('paste', function(e) {
        const items = e.clipboardData.items;
        
        for (let i = 0; i < items.length; i++) {
            const item = items[i];
            
            // 检查是否为图片类型
            if (item.type.indexOf('image') !== -1) {
                const file = item.getAsFile();
                if (file) {
                    handleFileUpload(file);
                    break;
                }
            }
        }
    });

    // 处理文件上传
    function handleFileUpload(file) {
        // 验证文件类型和大小
        const allowedTypes = <?php echo json_encode($uploadConfig['allowed_types']); ?>;
        const maxSize = <?php echo $uploadConfig['max_file_size']; ?>;
        
        if (!allowedTypes.includes(file.type)) {
            alert('不支持的文件类型：' + file.type);
            return;
        }
        
        if (file.size > maxSize) {
            alert('文件大小超过限制（最大<?php echo $uploadConfig["max_file_size_mb"]; ?>MB）');
            return;
        }
        
        // 创建FormData并提交
        const formData = new FormData();
        formData.append('file', file);
        
        // 显示上传进度
        showUploadProgress();
        
        // 发送请求
        fetch('', {
            method: 'POST',
            body: formData
        })
        .then(response => response.text())
        .then(data => {
            // 重新加载页面以显示结果
            window.location.reload();
        })
        .catch(error => {
            console.error('上传失败:', error);
            alert('上传失败，请重试');
            hideUploadProgress();
        });
    }

    // 显示上传进度
    function showUploadProgress() {
        const progressDiv = document.createElement('div');
        progressDiv.id = 'uploadProgress';
        progressDiv.innerHTML = '<div style="text-align: center; padding: 20px; background-color: #e3f2fd; border-radius: 5px; margin-top: 20px;">正在上传文件...</div>';
        uploadArea.parentNode.appendChild(progressDiv);
    }

    // 隐藏上传进度
    function hideUploadProgress() {
        const progressDiv = document.getElementById('uploadProgress');
        if (progressDiv) {
            progressDiv.remove();
        }
    }
});
    </script>

</body>
</html>