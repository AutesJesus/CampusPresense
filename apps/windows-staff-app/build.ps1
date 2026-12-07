# Builds the Campus Presense Staff Windows app with the C# compiler that comes with Windows (.NET Framework 4.8).
# Output in .\dist:
#   Campus Presense Staff Setup.exe     installs for the current user (Start menu, desktop, uninstall entry)
#   Campus Presense Staff Portable.exe  runs from anywhere; keeps its data in a folder next to itself
# Both are the same program; the file name picks the mode. Usage: powershell -ExecutionPolicy Bypass -File build.ps1
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$dist = Join-Path $root 'dist'
$lib = Join-Path $root 'lib'
New-Item -ItemType Directory -Force $dist | Out-Null

# 1. App icon (.ico with sizes 16-256) from the site's 512 px logo.
$iconSource = Join-Path $root '..\htdocs\CampusPresense_2.0\assets\img\icon-512.png'
$ico = Join-Path $root 'app.ico'
Add-Type -AssemblyName System.Drawing
$source = [System.Drawing.Image]::FromFile((Resolve-Path $iconSource))
$images = foreach ($size in 16, 24, 32, 48, 64, 128, 256) {
    $bitmap = New-Object System.Drawing.Bitmap $size, $size
    $g = [System.Drawing.Graphics]::FromImage($bitmap)
    $g.InterpolationMode = 'HighQualityBicubic'; $g.SmoothingMode = 'HighQuality'; $g.PixelOffsetMode = 'HighQuality'
    $g.DrawImage($source, 0, 0, $size, $size)
    $stream = New-Object IO.MemoryStream
    $bitmap.Save($stream, [System.Drawing.Imaging.ImageFormat]::Png)
    $g.Dispose(); $bitmap.Dispose()
    , @($size, $stream.ToArray())
}
$source.Dispose()
$out = New-Object IO.MemoryStream
$writer = New-Object IO.BinaryWriter $out
$writer.Write([uint16]0); $writer.Write([uint16]1); $writer.Write([uint16]$images.Count)
$offset = 6 + 16 * $images.Count
foreach ($image in $images) {
    $size = $image[0]; $bytes = $image[1]
    $writer.Write([byte]($size % 256)); $writer.Write([byte]($size % 256)); $writer.Write([byte]0); $writer.Write([byte]0)
    $writer.Write([uint16]1); $writer.Write([uint16]32); $writer.Write([uint32]$bytes.Length); $writer.Write([uint32]$offset)
    $offset += $bytes.Length
}
foreach ($image in $images) { $writer.Write($image[1]) }
[IO.File]::WriteAllBytes($ico, $out.ToArray())
$writer.Dispose()

# 2. Compile (64-bit; the WebView2 files are packed inside the .exe).
$csc = Join-Path $env:WINDIR 'Microsoft.NET\Framework64\v4.0.30319\csc.exe'
$exe = Join-Path $dist 'Campus Presense Staff.exe'
$arguments = @(
    '/nologo', '/target:winexe', '/platform:x64', '/optimize+', '/codepage:65001', "/win32icon:$ico", "/out:$exe",
    "/reference:$lib\Microsoft.Web.WebView2.Core.dll", "/reference:$lib\Microsoft.Web.WebView2.WinForms.dll",
    '/reference:System.Windows.Forms.dll', '/reference:System.Drawing.dll',
    "/resource:$lib\Microsoft.Web.WebView2.Core.dll,Microsoft.Web.WebView2.Core.dll",
    "/resource:$lib\Microsoft.Web.WebView2.WinForms.dll,Microsoft.Web.WebView2.WinForms.dll",
    "/resource:$lib\WebView2Loader.dll,WebView2Loader.dll",
    (Join-Path $root 'src\CampusStaffApp.cs')
)
& $csc @arguments
if ($LASTEXITCODE -ne 0) { throw "Compiling failed ($LASTEXITCODE)" }

# 3. The two copies people get, plus a short read-me and the WebView2 licence.
Copy-Item $exe (Join-Path $dist 'Campus Presense Staff Setup.exe') -Force
Copy-Item $exe (Join-Path $dist 'Campus Presense Staff Portable.exe') -Force
Remove-Item $exe
Copy-Item (Join-Path $root 'installer\READ ME.txt') $dist -Force
Copy-Item (Join-Path $lib 'WebView2-LICENSE.txt') $dist -Force
Get-ChildItem $dist | Select-Object Name, @{ n = 'KB'; e = { [math]::Round($_.Length / 1KB) } } | Format-Table -AutoSize
