using System.Diagnostics;
using PrepiskaLauncher.Core;
using PrepiskaLauncher.Models;

namespace PrepiskaLauncher.Services;

/// <summary>Запуск DayZ с подключением к серверу и нужными модами.</summary>
public sealed class GameLauncher(SteamLibrary steam, WorkshopService workshop)
{
    /// <summary>Папка внутри DayZ, где создаются junction-ссылки @ИмяМода на папки Workshop.</summary>
    private const string ModLinksFolderName = "!dayzlauncher";

    /// <summary>
    /// Запускает DayZ напрямую. Если сервер без модов и прямой запуск не удался —
    /// пробует запуск через steam:// (моды таким способом передать нельзя).
    /// </summary>
    public async Task<OperationResult> LaunchAsync(DayZServer server, string playerName)
    {
        var canFallBackToSteam = server.ModIds.Count == 0;
        try
        {
            var direct = await LaunchDirectAsync(server, playerName);
            if (direct.Ok || !canFallBackToSteam)
                return direct;

            var viaSteam = LaunchViaSteam(server, playerName);
            return viaSteam.Ok
                ? OperationResult.Success($"Запущено через Steam URL. Причина: {direct.Message}")
                : viaSteam;
        }
        catch (Exception ex)
        {
            if (canFallBackToSteam && LaunchViaSteam(server, playerName).Ok)
                return OperationResult.Success($"Запущено через Steam URL. Ошибка прямого запуска: {ex.Message}");

            return OperationResult.Failure(ex.Message);
        }
    }

    /// <summary>Уже запущен DayZ_x64 или только что стартовал DayZ_BE (BattlEye-загрузчик).</summary>
    public static bool IsGameRunning()
    {
        foreach (var processName in new[] { "DayZ_x64", "DayZ_BE" })
        {
            foreach (var process in Process.GetProcessesByName(processName))
            {
                using (process)
                {
                    try
                    {
                        if (!process.HasExited
                            && (processName == "DayZ_x64" || DateTime.Now - process.StartTime < TimeSpan.FromMinutes(2)))
                            return true;
                    }
                    catch (System.ComponentModel.Win32Exception) { }
                    catch (InvalidOperationException) { }
                }
            }
        }

        return false;
    }

    /// <summary>
    /// Закрывает запущенный DayZ перед подключением к другому серверу: сначала как Alt+F4,
    /// через несколько секунд — принудительно. false — игра так и не закрылась.
    /// </summary>
    public static async Task<bool> CloseRunningGameAsync()
    {
        var processes = new[] { "DayZ_x64", "DayZ_BE" }.SelectMany(Process.GetProcessesByName).ToList();
        try
        {
            foreach (var process in processes)
            {
                try { process.CloseMainWindow(); }
                catch (InvalidOperationException) { }
            }

            if (!await WaitForExitAsync(processes, TimeSpan.FromSeconds(8)))
            {
                foreach (var process in processes)
                {
                    try
                    {
                        if (!process.HasExited)
                            process.Kill(entireProcessTree: true);
                    }
                    catch (Exception ex) when (ex is System.ComponentModel.Win32Exception or InvalidOperationException)
                    {
                        Log.Write($"Close DayZ: kill failed pid={SafeId(process)} error='{ex.Message}'");
                    }
                }

                if (!await WaitForExitAsync(processes, TimeSpan.FromSeconds(10)))
                    return false;
            }

            // Steam отмечает игру закрытой не мгновенно: без паузы новый запуск иногда упирается в «уже запущено».
            await Task.Delay(TimeSpan.FromSeconds(2));
            return !IsGameRunning();
        }
        finally
        {
            foreach (var process in processes)
                process.Dispose();
        }
    }

    private static async Task<bool> WaitForExitAsync(List<Process> processes, TimeSpan timeout)
    {
        var deadline = DateTime.UtcNow + timeout;
        while (DateTime.UtcNow < deadline)
        {
            if (processes.All(HasExited))
                return true;
            await Task.Delay(250);
        }

        return processes.All(HasExited);
    }

    private static bool HasExited(Process process)
    {
        try { return process.HasExited; }
        catch (Exception ex) when (ex is System.ComponentModel.Win32Exception or InvalidOperationException)
        {
            // Доступа к процессу нет (BattlEye) — проверяем по живым процессам с тем же PID.
            return Process.GetProcesses().All(p => { using (p) return p.Id != SafeId(process); });
        }
    }

    private static int SafeId(Process process)
    {
        try { return process.Id; }
        catch (InvalidOperationException) { return -1; }
    }

    private async Task<OperationResult> LaunchDirectAsync(DayZServer server, string playerName)
    {
        var dayzPath = steam.FindDayZInstallPath();
        if (dayzPath is null)
            return OperationResult.Failure("DayZ не найден. Укажите переменную DAYZ_PATH с папкой игры.");

        var battlEyeExe = Path.Combine(dayzPath, "DayZ_BE.exe");
        var gameExe = File.Exists(battlEyeExe) ? battlEyeExe : Path.Combine(dayzPath, "DayZ_x64.exe");
        if (!File.Exists(gameExe))
            return OperationResult.Failure($"Исполняемый файл DayZ не найден в {dayzPath}");

        var args = new List<string>();
        if (gameExe == battlEyeExe)
            args.AddRange(["0", "1", "1", "-exe", "DayZ_x64.exe"]);

        if (server.ModIds.Count > 0)
        {
            var modPaths = await PrepareModPathsAsync(dayzPath, server);
            if (modPaths.Count > 0)
                args.Add($"-mod={string.Join(';', modPaths)}");
        }

        args.AddRange(ConnectArguments(server, playerName));

        Process.Start(new ProcessStartInfo
        {
            FileName = gameExe,
            WorkingDirectory = dayzPath,
            UseShellExecute = false,
            CreateNoWindow = true,
            Arguments = string.Join(' ', args.Select(QuoteArgument))
        });

        return OperationResult.Success("DayZ запущен.");
    }

    private static OperationResult LaunchViaSteam(DayZServer server, string playerName)
    {
        var args = string.Join(' ', ConnectArguments(server, playerName));
        var url = $"steam://run/{SteamLibrary.DayZAppId}//{Uri.EscapeDataString(args)}";
        Process.Start(new ProcessStartInfo { FileName = url, UseShellExecute = true });
        return OperationResult.Success(url);
    }

    private static string[] ConnectArguments(DayZServer server, string playerName)
    {
        var gamePort = server.GamePort > 0 ? server.GamePort : server.Port;
        var queryPort = server.QueryPort > 0 ? server.QueryPort : gamePort;
        return
        [
            $"-name={PlayerNames.Normalize(playerName)}",
            $"-connect={server.Ip}:{gamePort}:{queryPort}"
        ];
    }

    /// <summary>
    /// Создаёт junction-ссылки с читаемыми именами на папки модов и возвращает пути для -mod=.
    /// </summary>
    private async Task<List<string>> PrepareModPathsAsync(string dayzPath, DayZServer server)
    {
        var status = await workshop.RunAsync(WorkshopAction.Status, server.ModIds, TimeSpan.FromMinutes(5));
        if (!status.Ok)
            throw new InvalidOperationException(status.Error ?? "Не удалось запросить статус Workshop.");

        var requestedIds = server.ModIds.Where(id => !string.IsNullOrWhiteSpace(id)).ToHashSet(StringComparer.Ordinal);
        var returnedIds = status.Results.Select(item => item.Id).ToHashSet(StringComparer.Ordinal);
        if (!requestedIds.IsSubsetOf(returnedIds))
            throw new InvalidOperationException("Steam не вернул статус для всех модов сервера.");

        var linksRoot = Path.Combine(dayzPath, ModLinksFolderName);
        Directory.CreateDirectory(linksRoot);

        var libraryRoots = steam.LibraryRoots();
        var modPaths = new List<string>();
        var prepared = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);

        // Сервера перечисляют зависимые моды раньше базовых (например, "PODPIVAS Lite" перед
        // "PODPIVAS" и CF), а DayZ должен загружать базовые моды первыми — поэтому идём с конца.
        foreach (var item in status.Results.AsEnumerable().Reverse())
        {
            if (!requestedIds.Contains(item.Id))
                continue;

            if (!steam.IsWorkshopModReady(item.Id, libraryRoots))
                throw new InvalidOperationException($"Мод {item.Name} ({item.Id}) ещё загружается в Steam.");

            var displayName = !string.IsNullOrWhiteSpace(item.Name)
                ? item.Name
                : server.ModNameAt(server.ModIds.IndexOf(item.Id)) is { Length: > 0 } serverName ? serverName : $"mod_{item.Id}";

            var folderName = ModFolderName(displayName, item.Id);
            var link = ModLinkPath(linksRoot, folderName);
            var target = SteamLibrary.FindVerifiedWorkshopContentDirectory(item.Id, libraryRoots, item.Path);
            if (link is null || target is null)
                throw new InvalidOperationException($"Мод {item.Name} ({item.Id}) не найден в проверенном каталоге Workshop.");

            if (prepared.TryGetValue(folderName, out var previousTarget)
                && !string.Equals(previousTarget, target, StringComparison.OrdinalIgnoreCase))
                throw new InvalidOperationException($"Ссылки модов совпали по имени и ведут в разные каталоги: {folderName}");

            prepared[folderName] = target;
            CreateJunction(link, target, item.Id);
            modPaths.Add(Directory.Exists(link) ? link : target);
        }

        return modPaths;
    }

    private static void CreateJunction(string link, string target, string modId)
    {
        var verified = SteamLibrary.CanonicalWorkshopContentDirectory(target, modId);
        if (verified is null || !string.Equals(verified, target, StringComparison.OrdinalIgnoreCase))
            throw new InvalidOperationException("Цель ссылки мода не является каталогом Workshop для этого ID.");

        var parent = Path.GetDirectoryName(link);
        if (string.IsNullOrEmpty(parent) || string.Equals(Path.GetFullPath(link), verified, StringComparison.OrdinalIgnoreCase))
            throw new InvalidOperationException("Некорректный путь ссылки мода.");

        Directory.CreateDirectory(parent);
        var linkArgument = FormatCmdArgument(link);
        var targetArgument = FormatCmdArgument(verified);
        if (Directory.Exists(link))
        {
            try { Directory.Delete(link); }
            catch { RunHidden("cmd", "/c rmdir " + linkArgument); }
        }

        var exitCode = RunHidden("cmd", "/c mklink /J " + linkArgument + " " + targetArgument);
        if (exitCode != 0 && !Directory.Exists(link))
            throw new InvalidOperationException("mklink /J не смог создать junction для мода.");
    }

    private static int RunHidden(string fileName, string arguments)
    {
        using var process = Process.Start(new ProcessStartInfo
        {
            FileName = fileName,
            Arguments = arguments,
            CreateNoWindow = true,
            UseShellExecute = false
        });
        process?.WaitForExit(5000);
        return process?.ExitCode ?? -1;
    }

    /// <summary>
    /// Имя junction внутри !dayzlauncher. ID мода всегда остаётся в имени, в том числе когда название обрезается до 120 символов.
    /// </summary>
    internal static string ModFolderName(string? name, string? modId)
    {
        const int maxLength = 120;
        var id = SanitizePathSegment(modId).Trim().TrimEnd('.', ' ');
        if (id.Length == 0)
            id = "mod";

        var body = SanitizePathSegment(name).Trim().TrimEnd('.', ' ');
        if (body.StartsWith('@'))
            body = body[1..].Trim().TrimEnd('.', ' ');
        if (body.Length == 0)
            body = "mod";

        var suffix = "_" + id;
        if (suffix.Length + 1 > maxLength)
            return "@" + id;

        var maxBody = maxLength - suffix.Length - 1;
        if (body.Length > maxBody)
        {
            body = body[..maxBody];
            if (body.Length > 0 && char.IsHighSurrogate(body[^1]))
                body = body[..^1];
            body = body.TrimEnd('.', ' ', '_');
        }

        if (body.Length == 0)
            body = "mod";

        var folder = "@" + body + suffix;
        return folder.Length > maxLength ? "@" + id : folder;
    }

    /// <summary>Полный путь прямой дочерней ссылки. null, если имя выходит из каталога ссылок.</summary>
    internal static string? ModLinkPath(string linksRoot, string folderName)
    {
        if (string.IsNullOrWhiteSpace(linksRoot)
            || string.IsNullOrWhiteSpace(folderName)
            || folderName is "." or ".."
            || folderName.IndexOfAny(['\\', '/', Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar]) >= 0)
            return null;

        string root;
        string link;
        try
        {
            root = Path.GetFullPath(linksRoot);
            link = Path.GetFullPath(Path.Combine(root, folderName));
        }
        catch (Exception ex) when (ex is ArgumentException or NotSupportedException or PathTooLongException or IOException)
        {
            return null;
        }

        var parent = Path.GetDirectoryName(link.TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar));
        if (parent is null || !string.Equals(parent, root.TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar), StringComparison.OrdinalIgnoreCase))
            return null;

        return link;
    }

    /// <summary>Аргумент cmd в кавычках. Кавычки и перевод строки отклоняются, % экранируется, хвостовой слэш не экранирует кавычку.</summary>
    internal static string FormatCmdArgument(string path)
    {
        if (path.IndexOfAny(['"', '\r', '\n']) >= 0)
            throw new InvalidOperationException("Путь мода содержит недопустимые символы.");

        var trimmed = path.TrimEnd('\\', '/');
        if (trimmed.Length == 2 && trimmed[1] == ':')
            trimmed = path;

        if (trimmed.Length == 0)
            throw new InvalidOperationException("Путь мода содержит недопустимые символы.");

        return "\"" + trimmed.Replace("%", "%%") + "\"";
    }

    private static string SanitizePathSegment(string? value)
    {
        if (string.IsNullOrEmpty(value))
            return "";

        var invalidChars = Path.GetInvalidFileNameChars().Concat(['<', '>', ':', '"', '/', '\\', '|', '?', '*']).ToHashSet();
        return new string(value.Select(ch => invalidChars.Contains(ch) || char.IsControl(ch) ? '_' : ch).ToArray());
    }

    private static string QuoteArgument(string value) =>
        value.Contains(' ') || value.Contains(';') ? $"\"{value.Replace("\"", "\\\"")}\"" : value;
}
