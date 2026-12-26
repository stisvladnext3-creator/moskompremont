using System.Net;
using System.Buffers.Binary;
using System.Security.Cryptography;
using System.Net.NetworkInformation;
using System.Net.Sockets;

namespace ServiceLib.Services;

// Capture before creating Wintun/utun: reading DNS afterwards may select the
// tunnel's own resolver and send direct-site queries back into that resolver.
public static class MoskomNetworkDns
{
    public static bool HasIpv6Route()
    {
        if (!Socket.OSSupportsIPv6) return false;
        try
        {
            // UDP connect only asks the OS for a route/source address; it sends
            // no packet. Capture before TUN adds its synthetic IPv6 interface.
            using var socket = new Socket(AddressFamily.InterNetworkV6, SocketType.Dgram, ProtocolType.Udp);
            socket.Connect(new IPEndPoint(IPAddress.Parse("2606:4700:4700::1111"), 53));
            return socket.LocalEndPoint is IPEndPoint endpoint
                && !endpoint.Address.Equals(IPAddress.IPv6Any) && !IPAddress.IsLoopback(endpoint.Address)
                && !endpoint.Address.IsIPv6LinkLocal && !endpoint.Address.IsIPv6SiteLocal
                && !endpoint.Address.Equals(IPAddress.Parse("fdfe:dcba:9876::1"));
        }
        catch (SocketException) { return false; }
    }

    // sing-box's UDP transport uses one server, unlike the Windows resolver
    // which retries the other addresses on the adapter. Test the transport
    // we will actually use before installing routes. Do not query public DNS
    // servers outside the adapter's own list.
    public static async Task<(string Address, string Transport)> ChooseAsync(
        IReadOnlyList<string> servers, CancellationToken token)
    {
        foreach (var (transport, host) in new[] { ("udp", "www.msftconnecttest.com"), ("udp", "example.com"), ("tcp", "example.com") })
        {
            using var timeout = CancellationTokenSource.CreateLinkedTokenSource(token);
            timeout.CancelAfter(TimeSpan.FromMilliseconds(1800));
            var checks = servers.Take(6).Select(async server =>
                (Address:server, Ok:await RespondsAsync(server, transport, host, timeout.Token))).ToArray();
            foreach (var check in checks)
            {
                var response = await check;
                token.ThrowIfCancellationRequested();
                if (response.Ok)
                {
                    timeout.Cancel();
                    return (response.Address, transport);
                }
            }
        }
        throw new InvalidOperationException("DNS текущей сети не отвечает. Проверьте DNS в настройках Windows. Маршруты не изменены.");
    }

    private static async Task<bool> RespondsAsync(string server, string transport, string host, CancellationToken token)
    {
        if (!IPAddress.TryParse(server, out var address)) return false;
        using var buffer = new MemoryStream();
        buffer.Write(new byte[] { 0,0,1,0,0,1,0,0,0,0,0,0 });
        foreach (var label in host.Split('.'))
        {
            buffer.WriteByte((byte)label.Length);
            buffer.Write(System.Text.Encoding.ASCII.GetBytes(label));
        }
        buffer.Write(new byte[] { 0,0,1,0,1 });
        var query = buffer.ToArray();
        RandomNumberGenerator.Fill(query.AsSpan(0,2));
        try
        {
            var endPoint = new IPEndPoint(address, 53);
            byte[] reply;
            if (transport == "udp")
            {
                using var udp = new UdpClient(address.AddressFamily);
                udp.Connect(endPoint);
                await udp.SendAsync(query, query.Length);
                reply = (await udp.ReceiveAsync(token)).Buffer;
            }
            else
            {
                using var tcp = new TcpClient(address.AddressFamily);
                await tcp.ConnectAsync(address, 53, token);
                using var stream = tcp.GetStream();
                var length = new byte[2];
                BinaryPrimitives.WriteUInt16BigEndian(length,(ushort)query.Length);
                await stream.WriteAsync(length, token);
                await stream.WriteAsync(query, token);
                await stream.ReadExactlyAsync(length, token);
                reply = new byte[BinaryPrimitives.ReadUInt16BigEndian(length)];
                await stream.ReadExactlyAsync(reply, token);
            }
            return reply.Length >= query.Length && reply[0] == query[0] && reply[1] == query[1]
                && (reply[2] & 0x82) == 0x80 && (reply[3] & 15) == 0
                && BinaryPrimitives.ReadUInt16BigEndian(reply.AsSpan(6)) > 0;
        }
        catch (Exception ex) when (ex is SocketException or IOException or OperationCanceledException)
        {
            return false;
        }
    }

    public static IReadOnlyList<string> Capture()
    {
        IPAddress? preferred = null;
        try
        {
            using var socket = new Socket(AddressFamily.InterNetwork, SocketType.Dgram, ProtocolType.Udp);
            socket.Connect(new IPEndPoint(IPAddress.Parse("1.1.1.1"), 53)); // Route lookup only; sends no packet.
            preferred = (socket.LocalEndPoint as IPEndPoint)?.Address;
        }
        catch (SocketException) { }
        var adapters = NetworkInterface.GetAllNetworkInterfaces()
            .Where(n => n.OperationalStatus == OperationalStatus.Up && n.NetworkInterfaceType is not NetworkInterfaceType.Loopback and not NetworkInterfaceType.Tunnel)
            .Select(n => n.GetIPProperties())
            .OrderByDescending(p => preferred != null && p.UnicastAddresses.Any(a => a.Address.Equals(preferred)))
            .ThenByDescending(p => p.GatewayAddresses.Any(a => !a.Address.Equals(IPAddress.Any) && !a.Address.Equals(IPAddress.IPv6Any)));
        foreach (var adapter in adapters)
        {
            var servers = adapter.DnsAddresses.Where(a => !a.Equals(IPAddress.Any) && !a.Equals(IPAddress.IPv6Any)
                && !a.IsIPv6SiteLocal && !a.IsIPv6LinkLocal && a.ToString() is not "172.19.0.2" and not "fdfe:dcba:9876::2")
                .OrderBy(a => a.AddressFamily == AddressFamily.InterNetwork ? 0 : 1)
                .Select(a => a.ToString()).Distinct().ToArray();
            if (servers.Length > 0) return servers;
        }
        throw new InvalidOperationException("Не найдены DNS-серверы текущего подключения. Проверьте Wi-Fi или кабель и повторите подключение.");
    }
}
